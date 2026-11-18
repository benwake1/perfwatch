<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/** App-wide settings edited from the dashboard. Values are encrypted with APP_KEY. */
class Setting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public static function get(string $key): ?string
    {
        $value = static::query()->whereKey($key)->value('value');
        if ($value === null) {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null; // APP_KEY changed since it was saved
        }
    }

    public static function put(string $key, ?string $value): void
    {
        if ($value === null || $value === '') {
            static::query()->whereKey($key)->delete();

            return;
        }

        static::query()->updateOrCreate(['key' => $key], ['value' => Crypt::encryptString($value)]);
    }
}
