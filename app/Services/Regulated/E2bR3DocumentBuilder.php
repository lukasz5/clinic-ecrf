<?php

namespace App\Services\Regulated;

use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use Illuminate\Validation\ValidationException;

/**
 * Deterministic local ICSR XML projection. It deliberately identifies itself as
 * a Clinic draft profile; official receiver XSD/business-rule validation still
 * has to approve this payload before a live gateway may accept it.
 */
final class E2bR3DocumentBuilder
{
    public const PROFILE = 'clinic-e2b-r3-local-draft-v2';

    private const NS = 'urn:hl7-org:v3';

    public function build(array $susarSnapshot, string $messageIdentifier, string $receiverIdentifier): string
    {
        $canonical = $susarSnapshot['canonical_safety'] ?? null;
        $sponsor = $susarSnapshot['sponsor_assessment'] ?? null;
        if (! is_array($canonical) || ! is_array($sponsor) || ($susarSnapshot['decision'] ?? null) !== 'susar') {
            throw ValidationException::withMessages(['snapshot' => 'E2B wymaga kompletnego snapshotu z decyzją SUSAR.']);
        }
        $case = $canonical['case'] ?? [];
        $patient = $canonical['patient'] ?? [];
        $reporter = $canonical['reporter'] ?? [];
        $reaction = $canonical['reaction'] ?? [];
        $products = $canonical['suspect_products'] ?? [];
        if (! is_array($case) || ! is_array($patient) || ! is_array($reporter)
            || ! is_array($reaction) || ! is_array($products) || $products === []) {
            throw ValidationException::withMessages(['snapshot' => 'Canonical safety snapshot nie zawiera pełnego minimum ICSR.']);
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = false;
        $document->preserveWhiteSpace = false;
        $root = $document->createElementNS(self::NS, 'MCCI_IN200100UV01');
        $root->setAttribute('ITSVersion', 'XML_1.0');
        $root->setAttribute('profile', self::PROFILE);
        $document->appendChild($root);

        $this->node($document, $root, 'id', null, ['extension' => $messageIdentifier]);
        $this->node($document, $root, 'creationTime', null, [
            'value' => CarbonImmutable::parse($susarSnapshot['finalized_at'])->utc()->format('YmdHis').'+0000',
        ]);
        $this->node($document, $root, 'processingCode', null, ['code' => 'P']);
        $this->node($document, $root, 'processingModeCode', null, ['code' => 'T']);
        $this->node($document, $root, 'acceptAckCode', null, ['code' => 'AL']);

        $receiver = $this->node($document, $root, 'receiver', null, ['typeCode' => 'RCV']);
        $receiverDevice = $this->node($document, $receiver, 'device', null, ['classCode' => 'DEV', 'determinerCode' => 'INSTANCE']);
        $this->node($document, $receiverDevice, 'id', null, ['extension' => $receiverIdentifier]);
        $sender = $this->node($document, $root, 'sender', null, ['typeCode' => 'SND']);
        $senderDevice = $this->node($document, $sender, 'device', null, ['classCode' => 'DEV', 'determinerCode' => 'INSTANCE']);
        $this->node($document, $senderDevice, 'id', null, ['extension' => 'clinic.strefaankiet.pl']);

        $control = $this->node($document, $root, 'controlActProcess', null, ['classCode' => 'CACT', 'moodCode' => 'EVN']);
        $subject = $this->node($document, $control, 'subject', null, ['typeCode' => 'SUBJ']);
        $event = $this->node($document, $subject, 'investigationEvent', null, ['classCode' => 'INVSTG', 'moodCode' => 'EVN']);
        $this->node($document, $event, 'id', null, ['extension' => (string) ($case['case_number'] ?? '')]);
        $this->node($document, $event, 'code', null, ['code' => 'SUSAR']);
        $this->node($document, $event, 'statusCode', null, ['code' => 'active']);
        $this->node($document, $event, 'effectiveTime', null, [
            'value' => CarbonImmutable::parse($case['sponsor_awareness_at'])->utc()->format('YmdHis').'+0000',
        ]);

        $patientComponent = $this->node($document, $event, 'component', null, ['typeCode' => 'COMP']);
        $patientRole = $this->node($document, $patientComponent, 'primaryRole', null, ['classCode' => 'INVSBJ']);
        $this->node($document, $patientRole, 'id', null, ['extension' => (string) ($patient['subject_key'] ?? '')]);
        if (! empty($patient['sex'])) {
            $this->node($document, $patientRole, 'administrativeGenderCode', null, ['code' => (string) $patient['sex']]);
        }
        if ($patient['age'] !== null && $patient['age'] !== '') {
            $this->node($document, $patientRole, 'ageQuantity', null, [
                'value' => (string) $patient['age'],
                'unit' => (string) ($patient['age_unit'] ?? 'a'),
            ]);
        }

        $reporterComponent = $this->node($document, $event, 'component', null, ['typeCode' => 'COMP']);
        $reporterObservation = $this->node($document, $reporterComponent, 'observationEvent', null, ['classCode' => 'OBS', 'moodCode' => 'EVN']);
        $this->node($document, $reporterObservation, 'code', null, ['code' => 'REPORTER']);
        $this->node($document, $reporterObservation, 'value', null, [
            'qualification' => (string) ($reporter['qualification'] ?? ''),
            'country' => (string) ($reporter['country_code'] ?? ''),
        ]);

        $reactionComponent = $this->node($document, $event, 'component', null, ['typeCode' => 'COMP']);
        $reactionObservation = $this->node($document, $reactionComponent, 'observationEvent', null, ['classCode' => 'OBS', 'moodCode' => 'EVN']);
        $this->node($document, $reactionObservation, 'code', null, array_filter([
            'code' => $reaction['meddra_code'] ?? null,
            'codeSystemName' => ! empty($reaction['meddra_code']) ? 'MedDRA' : null,
            'codeSystemVersion' => $reaction['meddra_version'] ?? null,
            'displayName' => (string) ($reaction['verbatim_term'] ?? ''),
        ], fn ($value) => $value !== null && $value !== ''));
        $this->node($document, $reactionObservation, 'text', (string) ($reaction['narrative'] ?? ''));
        $this->node($document, $reactionObservation, 'effectiveTime', null, [
            'value' => CarbonImmutable::parse($reaction['onset_at'])->utc()->format('YmdHis').'+0000',
        ]);
        $this->node($document, $reactionObservation, 'outcomeCode', null, ['code' => (string) ($reaction['outcome'] ?? 'unknown')]);

        foreach ((array) ($sponsor['seriousness_criteria'] ?? []) as $criterion) {
            $component = $this->node($document, $event, 'component', null, ['typeCode' => 'COMP']);
            $observation = $this->node($document, $component, 'observationEvent', null, ['classCode' => 'OBS', 'moodCode' => 'EVN']);
            $this->node($document, $observation, 'code', null, ['code' => 'SERIOUSNESS']);
            $this->node($document, $observation, 'value', null, ['code' => (string) $criterion]);
        }

        foreach ($products as $index => $product) {
            if (! is_array($product)) {
                throw ValidationException::withMessages(['snapshot' => 'Nieprawidłowy produkt podejrzany w snapshotcie.']);
            }
            $component = $this->node($document, $event, 'component', null, ['typeCode' => 'COMP']);
            $exposure = $this->node($document, $component, 'substanceAdministrationEvent', null, ['classCode' => 'SBADM', 'moodCode' => 'EVN']);
            $this->node($document, $exposure, 'id', null, ['extension' => 'SUSPECT-'.($index + 1)]);
            $this->node($document, $exposure, 'consumableProduct', null, array_filter([
                'name' => $product['product_name'] ?? null,
                'activeSubstance' => $product['active_substance'] ?? null,
                'productCode' => $product['product_code'] ?? null,
            ], fn ($value) => $value !== null && $value !== ''));
            if (($product['dose'] ?? null) !== null) {
                $this->node($document, $exposure, 'doseQuantity', null, [
                    'value' => (string) $product['dose'],
                    'unit' => (string) ($product['dose_unit'] ?? ''),
                ]);
            }
            if (! empty($product['route'])) {
                $this->node($document, $exposure, 'routeCode', null, ['code' => (string) $product['route']]);
            }
            if (! empty($product['action_taken'])) {
                $this->node($document, $exposure, 'actionCode', null, ['code' => (string) $product['action_taken']]);
            }
        }

        $assessmentComponent = $this->node($document, $event, 'component', null, ['typeCode' => 'COMP']);
        $assessment = $this->node($document, $assessmentComponent, 'observationEvent', null, ['classCode' => 'OBS', 'moodCode' => 'EVN']);
        $this->node($document, $assessment, 'code', null, ['code' => 'SPONSOR_ASSESSMENT']);
        $this->node($document, $assessment, 'value', null, [
            'causality' => (string) ($sponsor['causality'] ?? ''),
            'expectedness' => (string) ($sponsor['expectedness'] ?? ''),
        ]);

        $xml = $document->saveXML();
        if (! is_string($xml) || $xml === '') {
            throw ValidationException::withMessages(['payload_xml' => 'Nie udało się utworzyć XML E2B.']);
        }
        $this->assertXmlText($xml);

        return $xml;
    }

    public function sourceHash(array $snapshot): string
    {
        return hash('sha256', CanonicalJson::encode($snapshot));
    }

    private function node(DOMDocument $document, DOMElement $parent, string $name, ?string $text = null, array $attributes = []): DOMElement
    {
        $element = $document->createElementNS(self::NS, $name);
        foreach ($attributes as $attribute => $value) {
            $element->setAttribute($attribute, $this->xmlValue((string) $value));
        }
        if ($text !== null) {
            $element->appendChild($document->createTextNode($this->xmlValue($text)));
        }
        $parent->appendChild($element);

        return $element;
    }

    private function xmlValue(string $value): string
    {
        if (preg_match('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', $value)) {
            throw ValidationException::withMessages(['payload_xml' => 'Dane zawierają znak niedozwolony w XML 1.0.']);
        }

        return $value;
    }

    private function assertXmlText(string $xml): void
    {
        if (str_contains(strtoupper($xml), '<!DOCTYPE') || str_contains(strtoupper($xml), '<!ENTITY')) {
            throw ValidationException::withMessages(['payload_xml' => 'DTD i encje zewnętrzne są zabronione.']);
        }
    }
}
