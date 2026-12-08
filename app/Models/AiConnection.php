<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class AiConnection extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'provider',
        'model',
        'api_key',
        'is_enabled',
    ];

    protected $hidden = [
        'api_key',
    ];

    protected $casts = [
        'api_key' => 'encrypted',
        'is_enabled' => 'boolean',
    ];

    /**
     * Últimos cuatro caracteres de la clave, para confirmar cuál está guardada
     * sin volver a mostrarla.
     */
    public function maskedKey(): ?string
    {
        try {
            $key = $this->api_key;
        } catch (\Throwable) {
            return null;
        }

        if (! is_string($key) || $key === '') {
            return null;
        }

        return '····'.substr($key, -4);
    }
}
