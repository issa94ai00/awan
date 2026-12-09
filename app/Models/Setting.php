<?php

namespace App\Models;

use App\Services\AuditService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    use HasFactory;

    protected $table = 'settings';

    protected $fillable = [
        'key',
        'value',
        'type',
        'group',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saved(function (Setting $setting) {
            if (! $setting->wasRecentlyCreated && ! $setting->wasChanged('value')) {
                return;
            }

            $old = $setting->wasRecentlyCreated ? null : $setting->getOriginal('value');
            static::audit(
                $setting->wasRecentlyCreated ? AuditLog::ACTION_CREATE : AuditLog::ACTION_UPDATE,
                $setting,
                $old,
                $setting->value
            );
        });

        static::deleted(fn (Setting $setting) => static::audit(AuditLog::ACTION_DELETE, $setting, $setting->value, null));
    }

    /** Records a system-parameter change; secrets are masked and a failure never blocks the save. */
    private static function audit(string $action, Setting $setting, mixed $old, mixed $new): void
    {
        $mask = preg_match('/password|secret|token|api_?key|private/i', (string) $setting->key);
        $show = fn ($v) => $v === null ? null : ($mask ? '***' : (is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE)));

        try {
            app(AuditService::class)->log(
                $action,
                'setting',
                $setting->id,
                "Setting {$setting->key}",
                ['value' => $show($old)],
                ['value' => $show($new)],
                AuditLog::MODULE_SETTINGS,
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function get(string $key, $default = null)
    {
        $setting = self::where('key', $key)->first();
        return $setting ? $setting->value : $default;
    }

    public static function set(string $key, $value): void
    {
        self::updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );
    }

    public static function getGroup(string $group): array
    {
        return self::where('group', $group)
            ->pluck('value', 'key')
            ->toArray();
    }

    public static function allAsArray(): array
    {
        return self::all()->pluck('value', 'key')->toArray();
    }
}
