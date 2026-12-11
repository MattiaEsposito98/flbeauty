<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Impostazione del negozio modificabile dal pannello (es. codice di benvenuto attivo, percentuale).
 * Senza riga nel database vale il default passato a get(), di solito da config/shop.php.
 */
class Setting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $setting = static::query()->find($key);

        return $setting ? $setting->value : $default;
    }

    public static function set(string $key, mixed $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
