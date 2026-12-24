<?php

namespace App\Services\Crf;

use App\Models\CrfFormInstance;
use App\Models\CrfRepeatingGroupRow;
use App\Services\Audit\CanonicalJson;

class CrfRecordSnapshotService
{
    public function snapshot(CrfFormInstance $instance, ?array $data = null): array
    {
        $instance->loadMissing('form');
        if (($instance->form->schema_definition['version'] ?? null) !== 'clinic-crf.v3') {
            return $data ?? $instance->data ?? [];
        }

        $rows = CrfRepeatingGroupRow::query()
            ->where('crf_form_instance_id', $instance->id)
            ->orderBy('group_path')->orderBy('position')->orderBy('id')
            ->get()
            ->map(fn (CrfRepeatingGroupRow $row): array => [
                'uuid' => $row->uuid,
                'group_path' => $row->group_path,
                'position' => $row->position,
                'revision' => $row->revision,
                'status' => $row->status,
                'data' => $row->data,
                'data_sha256' => $row->data_sha256,
                'tombstone_reason' => $row->tombstone_reason,
            ])->all();

        return [
            'contract' => 'clinic-crf-record.v3',
            'form_uuid' => $instance->form->uuid,
            'schema_sha256' => $instance->form->schema_sha256,
            'data' => $data ?? $instance->data ?? [],
            'repeating_group_rows' => $rows,
        ];
    }

    public function hash(CrfFormInstance $instance, ?array $data = null): string
    {
        return hash('sha256', CanonicalJson::encode($this->snapshot($instance, $data)));
    }
}
