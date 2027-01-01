<?php

namespace App\Services\DataManagement;

use Illuminate\Support\Str;

class CdiscOdmExportService
{
    public function toXml(array $clinicalData): string
    {
        $studyOid = 'STUDY.'.Str::upper($this->oid((string) $clinicalData['study']['uuid']));
        $metadataOid = 'MDV.'.($clinicalData['study']['protocol_version'] ?? 1);
        $forms = $this->forms($clinicalData);
        $events = $this->events($clinicalData, $forms);
        $createdAt = now('UTC')->toIso8601String();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<ODM xmlns="http://www.cdisc.org/ns/odm/v1.3" xmlns:clinic="https://clinic.strefaankiet.pl/odm/extensions/v1" ODMVersion="1.3.2" FileType="Snapshot" FileOID="'
            .$this->x('CLINIC.'.($clinicalData['export']['uuid'] ?? Str::uuid())).'" CreationDateTime="'.$this->x($createdAt).'" Originator="Clinic StrefaAnkiet eCRF">'."\n";
        $xml .= '  <Study OID="'.$this->x($studyOid).'">'."\n";
        $xml .= '    <GlobalVariables><StudyName>'.$this->x((string) $clinicalData['study']['title']).'</StudyName><StudyDescription>'
            .$this->x((string) $clinicalData['study']['code']).'</StudyDescription><ProtocolName>'
            .$this->x((string) $clinicalData['study']['protocol_number']).'</ProtocolName></GlobalVariables>'."\n";
        $xml .= '    <MetaDataVersion OID="'.$this->x($metadataOid).'" Name="Protocol v'.$this->x((string) ($clinicalData['study']['protocol_version'] ?? 1)).'">'."\n";

        foreach ($events as $event) {
            $xml .= '      <StudyEventDef OID="'.$this->x($event['oid']).'" Name="'.$this->x($event['name'])
                .'" Repeating="'.(($event['repeating'] ?? false) ? 'Yes' : 'No').'" Type="'
                .(($event['type'] ?? 'scheduled') === 'unscheduled' ? 'Unscheduled' : 'Scheduled').'">'."\n";
            foreach (array_values($event['forms']) as $order => $form) {
                $xml .= '        <FormRef FormOID="'.$this->x($this->formOid($form)).'" Mandatory="No" OrderNumber="'.($order + 1).'"/>'."\n";
            }
            $xml .= "      </StudyEventDef>\n";
        }

        foreach ($forms as $form) {
            $formOid = $this->formOid($form);
            $groupOid = 'IG.'.$this->oid($formOid);
            $xml .= '      <FormDef OID="'.$this->x($formOid).'" Name="'.$this->x((string) $form['name']).'" Repeating="No"><ItemGroupRef ItemGroupOID="'.$this->x($groupOid).'" Mandatory="No"/>';
            foreach ($form['groups'] as $group) {
                $xml .= '<ItemGroupRef ItemGroupOID="'.$this->x($this->rowGroupOid($form, $group)).'" Mandatory="'.(((int) ($group['min_rows'] ?? 0)) > 0 ? 'Yes' : 'No').'"/>';
            }
            $xml .= "</FormDef>\n";
        }
        foreach ($forms as $form) {
            $formOid = $this->formOid($form);
            $groupOid = 'IG.'.$this->oid($formOid);
            $xml .= '      <ItemGroupDef OID="'.$this->x($groupOid).'" Name="'.$this->x((string) $form['name']).'" Repeating="No">'."\n";
            foreach ($form['fields'] as $field) {
                $xml .= '        <ItemRef ItemOID="'.$this->x($this->itemOid($form, (string) $field['path'])).'" Mandatory="'.(($field['required'] ?? false) ? 'Yes' : 'No').'"/>'."\n";
            }
            $xml .= "      </ItemGroupDef>\n";
            foreach ($form['groups'] as $group) {
                $xml .= '      <ItemGroupDef OID="'.$this->x($this->rowGroupOid($form, $group)).'" Name="'.$this->x((string) $group['label']).'" Repeating="Yes">'."\n";
                foreach ($group['fields'] as $field) {
                    $xml .= '        <ItemRef ItemOID="'.$this->x($this->itemOid($form, $this->rowItemPath($group, $field))).'" Mandatory="'.(($field['required'] ?? false) ? 'Yes' : 'No').'"/>'."\n";
                }
                $xml .= "      </ItemGroupDef>\n";
            }
        }
        foreach ($forms as $form) {
            $items = collect($form['fields'])->map(fn (array $field): array => [(string) $field['path'], $field]);
            foreach ($form['groups'] as $group) {
                $items = $items->concat(array_map(fn (array $field): array => [$this->rowItemPath($group, $field), $field], $group['fields']));
            }
            foreach ($items as [$itemPath, $field]) {
                $xml .= '      <ItemDef OID="'.$this->x($this->itemOid($form, $itemPath)).'" Name="'.$this->x((string) ($field['label'] ?? $field['path'])).'" DataType="'.$this->x($this->dataType((string) ($field['type'] ?? 'string'))).'"';
                if (in_array($this->dataType((string) ($field['type'] ?? 'string')), ['text', 'string'], true)) {
                    $xml .= ' Length="'.max(1, min(10000, (int) ($field['max_length'] ?? 4000))).'"';
                }
                $xml .= '>';
                if (isset($field['unit'])) {
                    $xml .= '<Description><TranslatedText xml:lang="en">Unit: '.$this->x((string) $field['unit']).'</TranslatedText></Description>';
                }
                $xml .= '<Question><TranslatedText xml:lang="pl">'.$this->x((string) ($field['label'] ?? $field['path'])).'</TranslatedText></Question>';
                $xml .= "</ItemDef>\n";
            }
        }
        $xml .= "    </MetaDataVersion>\n  </Study>\n";
        $xml .= '  <ClinicalData StudyOID="'.$this->x($studyOid).'" MetaDataVersionOID="'.$this->x($metadataOid).'">'."\n";
        if (isset($clinicalData['study_build'])) {
            $xml .= '    <clinic:StudyBuild UUID="'.$this->x((string) $clinicalData['study_build']['uuid'])
                .'" Version="'.$this->x((string) $clinicalData['study_build']['version'])
                .'" ManifestSHA256="'.$this->x((string) $clinicalData['study_build']['manifest_sha256']).'"/>'."\n";
        }
        foreach ($clinicalData['subjects'] as $subject) {
            $xml .= '    <SubjectData SubjectKey="'.$this->x((string) $subject['subject_key']).'">'."\n";
            if (($subject['consents'] ?? []) !== []) {
                $xml .= "      <clinic:Consents>\n";
                foreach ($subject['consents'] as $consent) {
                    $xml .= '        <clinic:Consent UUID="'.$this->x((string) $consent['uuid'])
                        .'" Type="'.$this->x((string) $consent['consent_type'])
                        .'" Language="'.$this->x((string) ($consent['language_code'] ?? ''))
                        .'" DocumentVersion="'.$this->x((string) $consent['document_version'])
                        .'" DocumentSHA256="'.$this->x((string) $consent['document_sha256'])
                        .'" Status="'.$this->x((string) $consent['status'])
                        .'" EvidenceSHA256="'.$this->x((string) ($consent['decision_evidence_sha256'] ?? '')).'"/>'."\n";
                }
                $xml .= "      </clinic:Consents>\n";
            }
            foreach ($subject['visits'] as $visit) {
                $eventOid = $this->eventOid((string) $visit['code']);
                $repeatKey = in_array(($visit['visit_type'] ?? 'scheduled'), ['repeating', 'unscheduled'], true)
                    ? ' StudyEventRepeatKey="'.$this->x((string) ($visit['occurrence_number'] ?? 1)).'"'
                    : '';
                $xml .= '      <StudyEventData StudyEventOID="'.$this->x($eventOid).'"'.$repeatKey.'>'."\n";
                $xml .= '        <clinic:VisitOccurrence UUID="'.$this->x((string) ($visit['uuid'] ?? ''))
                    .'" Type="'.$this->x((string) ($visit['visit_type'] ?? 'scheduled'))
                    .'" OccurrenceNumber="'.$this->x((string) ($visit['occurrence_number'] ?? 1))
                    .'" Status="'.$this->x((string) ($visit['status'] ?? ''))
                    .'" BuildManifestSHA256="'.$this->x((string) ($visit['study_build']['manifest_sha256'] ?? '')).'"/>'."\n";
                if (($visit['expectations'] ?? []) !== []) {
                    $xml .= "        <clinic:FormExpectations>\n";
                    foreach ($visit['expectations'] as $expectation) {
                        $xml .= '          <clinic:FormExpectation UUID="'.$this->x((string) $expectation['uuid'])
                            .'" FormUUID="'.$this->x((string) ($expectation['form_uuid'] ?? ''))
                            .'" Required="'.(($expectation['required'] ?? false) ? 'Yes' : 'No')
                            .'" Status="'.$this->x((string) $expectation['status'])
                            .'" DefinitionSHA256="'.$this->x((string) $expectation['definition_sha256']).'"/>'."\n";
                    }
                    $xml .= "        </clinic:FormExpectations>\n";
                }
                foreach ($visit['forms'] as $formData) {
                    $form = $forms[$formData['form']['uuid']] ?? $this->form($formData['form']);
                    $formOid = $this->formOid($form);
                    $groupOid = 'IG.'.$this->oid($formOid);
                    $xml .= '        <FormData FormOID="'.$this->x($formOid).'"><ItemGroupData ItemGroupOID="'.$this->x($groupOid).'">'."\n";
                    foreach ($form['fields'] as $field) {
                        $path = (string) $field['path'];
                        $xml .= $this->itemData($this->itemOid($form, $path), (array) ($formData['data'] ?? []), $path);
                    }
                    $xml .= "        </ItemGroupData>\n";
                    foreach ($form['groups'] as $group) {
                        // A snapshot holds the current state, so a deleted row stays only in the JSON file and the audit trail.
                        $rows = collect($formData['repeating_group_rows'] ?? [])
                            ->where('group_path', $group['path'])->where('status', 'active')->sortBy('position');
                        foreach ($rows as $row) {
                            $xml .= '        <ItemGroupData ItemGroupOID="'.$this->x($this->rowGroupOid($form, $group))
                                .'" ItemGroupRepeatKey="'.$this->x((string) $row['position'])
                                .'" clinic:RowUUID="'.$this->x((string) $row['uuid']).'">'."\n";
                            foreach ($group['fields'] as $field) {
                                $xml .= $this->itemData($this->itemOid($form, $this->rowItemPath($group, $field)), (array) $row['data'], (string) $field['path']);
                            }
                            $xml .= "        </ItemGroupData>\n";
                        }
                    }
                    if (($formData['signatures'] ?? []) !== []) {
                        $xml .= "          <clinic:Signatures>\n";
                        foreach ($formData['signatures'] as $signature) {
                            $xml .= '            <clinic:Signature UUID="'.$this->x((string) $signature['uuid'])
                                .'" Version="'.$this->x((string) ($signature['signature_version'] ?? 1))
                                .'" Generation="'.$this->x((string) $signature['generation'])
                                .'" Meaning="'.$this->x((string) $signature['meaning'])
                                .'" SignerUUID="'.$this->x((string) ($signature['signer_uuid_snapshot'] ?? $signature['signer_uuid'] ?? ''))
                                .'" Role="'.$this->x((string) ($signature['signer_role_snapshot'] ?? ''))
                                .'" SignedRecordSHA256="'.$this->x((string) ($signature['signed_record_sha256'] ?? ''))
                                .'" SignatureSHA256="'.$this->x((string) ($signature['signature_sha256'] ?? '')).'"/>'."\n";
                        }
                        $xml .= "          </clinic:Signatures>\n";
                    }
                    $xml .= "        </FormData>\n";
                }
                $xml .= "      </StudyEventData>\n";
            }
            $xml .= "    </SubjectData>\n";
        }
        $xml .= "  </ClinicalData>\n</ODM>\n";

        return $xml;
    }

    private function forms(array $clinicalData): array
    {
        $forms = [];
        foreach ($clinicalData['subjects'] as $subject) {
            foreach ($subject['visits'] as $visit) {
                foreach ($visit['forms'] as $formData) {
                    $forms[$formData['form']['uuid']] = $this->form($formData['form']);
                }
            }
        }

        return $forms;
    }

    private function form(array $form): array
    {
        return [
            'uuid' => $form['uuid'],
            'code' => $form['code'],
            'name' => $form['name'],
            'version' => $form['version'],
            'fields' => array_values($form['schema_definition']['fields'] ?? []),
            'groups' => array_values($form['schema_definition']['groups'] ?? []),
        ];
    }

    private function events(array $clinicalData, array $forms): array
    {
        $events = [];
        foreach ($clinicalData['subjects'] as $subject) {
            foreach ($subject['visits'] as $visit) {
                $eventOid = $this->eventOid((string) $visit['code']);
                $events[$eventOid] ??= [
                    'oid' => $eventOid,
                    'name' => (string) ($visit['name'] ?? $visit['code']),
                    'repeating' => in_array(($visit['visit_type'] ?? 'scheduled'), ['repeating', 'unscheduled'], true),
                    'type' => $visit['visit_type'] ?? 'scheduled',
                    'forms' => [],
                ];
                $events[$eventOid]['repeating'] = $events[$eventOid]['repeating']
                    || in_array(($visit['visit_type'] ?? 'scheduled'), ['repeating', 'unscheduled'], true);
                foreach ($visit['forms'] as $formData) {
                    $form = $forms[$formData['form']['uuid']] ?? $this->form($formData['form']);
                    $events[$eventOid]['forms'][$form['uuid']] = $form;
                }
            }
        }

        return $events;
    }

    private function eventOid(string $code): string
    {
        return 'SE.'.Str::upper($this->oid($code));
    }

    private function formOid(array $form): string
    {
        return 'FORM.'.Str::upper($this->oid((string) $form['code'])).'.V'.(int) $form['version'];
    }

    private function itemOid(array $form, string $path): string
    {
        return 'IT.'.Str::upper($this->oid((string) $form['code'])).'.V'.(int) $form['version'].'.'.$this->oid($path);
    }

    private function rowGroupOid(array $form, array $group): string
    {
        return 'IG.'.$this->oid($this->formOid($form)).'.G.'.$this->oid((string) $group['path']);
    }

    /** Field paths are lower case, so the G segment keeps table items apart from ordinary fields. */
    private function rowItemPath(array $group, array $field): string
    {
        return 'G.'.$group['path'].'.'.$field['path'];
    }

    private function itemData(string $itemOid, array $data, string $path): string
    {
        [$present, $value] = $this->readPath($data, $path);

        // ODM absence represents missing data. A PHP null must
        // never be converted into an actual empty-string value.
        if (! $present || $value === null) {
            return '';
        }
        // A documented missing-data code is no value of the declared type.
        if (is_array($value) && is_array($value['__missing'] ?? null)) {
            $reason = (string) ($value['__missing']['reason'] ?? '');

            return '          <ItemData ItemOID="'.$this->x($itemOid).'" IsNull="Yes" clinic:MissingCode="'.$this->x((string) ($value['__missing']['code'] ?? '')).'"'
                .($reason === '' ? '' : ' clinic:MissingReason="'.$this->x($reason).'"').'/>'."\n";
        }

        return '          <ItemData ItemOID="'.$this->x($itemOid).'" Value="'.$this->x($this->value($value)).'"/>'."\n";
    }

    private function oid(string $value): string
    {
        return trim(preg_replace('/[^A-Za-z0-9_.-]+/', '_', $value) ?? '', '.');
    }

    private function dataType(string $type): string
    {
        return match ($type) {
            'integer' => 'integer',
            'number', 'decimal' => 'float',
            'date' => 'date',
            'datetime' => 'datetime',
            'boolean' => 'boolean',
            default => 'text',
        };
    }

    /** @return array{bool, mixed} */
    private function readPath(array $data, string $path): array
    {
        $value = $data;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return [false, null];
            }
            $value = $value[$segment];
        }

        return [true, $value];
    }

    private function value(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return '';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function x(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
