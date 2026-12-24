<?php

namespace App\Models;

use App\Casts\CrfSchemaDefinition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use JsonException;
use LogicException;
use stdClass;

class CrfForm extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'code', 'name', 'version', 'status', 'schema_definition',
        'schema_sha256', 'created_by', 'published_by', 'published_at',
    ];

    protected function casts(): array
    {
        return ['schema_definition' => CrfSchemaDefinition::class, 'published_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (CrfForm $form): void {
            if ($form->getOriginal('published_at') === null) {
                return;
            }

            if ($form->isDirty([
                'study_id', 'code', 'name', 'version', 'schema_definition', 'schema_sha256',
                'created_by', 'published_by', 'published_at',
            ])) {
                throw new LogicException('Published CRF definitions are immutable. Create a new version.');
            }

            if ($form->isDirty('status')) {
                $originalStatus = (string) $form->getOriginal('status');
                if ($originalStatus !== 'published' || $form->status !== 'retired') {
                    throw new LogicException('Published CRF status can only transition once to retired.');
                }
            }
        });

        static::deleting(function (CrfForm $form): void {
            if ($form->published_at !== null) {
                throw new LogicException('Published CRF definitions cannot be deleted.');
            }
        });
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function instances(): HasMany
    {
        return $this->hasMany(CrfFormInstance::class);
    }

    /** Return the shape-preserving JSON document retained in the database. */
    public function schemaDefinitionDocument(): stdClass
    {
        try {
            $definition = json_decode((string) $this->getRawOriginal('schema_definition'), false, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new LogicException('Stored CRF definition is not valid JSON.', previous: $exception);
        }
        if (! $definition instanceof stdClass) {
            throw new LogicException('Stored CRF definition must be a JSON object.');
        }

        return $definition;
    }
}
