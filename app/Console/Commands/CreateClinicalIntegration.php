<?php

namespace App\Console\Commands;

use App\Models\ClinicalIntegration;
use App\Models\Study;
use App\Models\StudySite;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class CreateClinicalIntegration extends Command
{
    protected $signature = 'clinic:integration-create {studyUuid : Globally unique study UUID} {name} {--site=} {--type=fhir_r4 : fhir_r4, hl7_v2 or participant_gateway}';

    protected $description = 'Create a per-study HL7/FHIR integration credential and display its secret once.';

    public function handle(): int
    {
        $study = Study::query()
            ->where('uuid', $this->argument('studyUuid'))
            ->first();
        if (! $study) {
            $this->error('Study UUID not found.');

            return self::FAILURE;
        }

        $type = (string) $this->option('type');
        if (! in_array($type, ['fhir_r4', 'hl7_v2', 'participant_gateway'], true)) {
            $this->error('Unsupported integration type. Allowed values: fhir_r4, hl7_v2, participant_gateway.');

            return self::FAILURE;
        }

        $site = null;
        if ($this->option('site')) {
            $site = StudySite::query()->where('study_id', $study->id)
                ->where(fn ($query) => $query->where('uuid', $this->option('site'))->orWhere('code', $this->option('site')))
                ->first();
            if (! $site) {
                $this->error('Site not found in this study.');

                return self::FAILURE;
            }
        }

        $keyId = 'clinic_'.Str::lower(Str::random(24));
        $secret = Str::random(64);
        ClinicalIntegration::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $study->tenant_id,
            'study_id' => $study->id,
            'study_site_id' => $site?->id,
            'name' => $this->argument('name'),
            'type' => $type,
            'key_id' => $keyId,
            'shared_secret' => $secret,
            'status' => 'active',
            'allowed_resource_types' => $type === 'fhir_r4' ? config('clinic.hl7_gate.default_resource_types') : [],
            'mapping_rules' => match ($type) {
                'hl7_v2' => ['hl7_v2' => ['allowed_message_types' => config('clinic.hl7_gate.hl7_v2_allowed_message_types')]],
                'participant_gateway' => ['contract' => 'clinic-participant-evidence.v1', 'auto_write' => false],
                default => [],
            },
        ]);

        $this->warn('Store the secret now. It will not be shown again.');
        $this->line('key_id='.$keyId);
        $this->line('secret='.$secret);

        return self::SUCCESS;
    }
}
