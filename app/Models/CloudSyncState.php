<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class CloudSyncState extends Model
{
    use HasFactory;

    protected $table = 'cloud_sync_states';

    protected $fillable = [
        'key',
        'value',
    ];

    public static function getValue(string $key, ?string $default = null): ?string
    {
        if (!Schema::hasTable('cloud_sync_states')) {
            return $default;
        }

        $value = static::where('key', $key)->value('value');

        return $value !== null ? (string) $value : $default;
    }

    public static function setValue(string $key, ?string $value): void
    {
        if (!Schema::hasTable('cloud_sync_states')) {
            return;
        }

        static::updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );
    }
}
