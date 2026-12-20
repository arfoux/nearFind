<?php

namespace App\Http\Requests\Region;

use Illuminate\Foundation\Http\FormRequest;

class StoreRegionRequest extends FormRequest
{
    /**
     * The route is already guarded by `auth:seal`.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'latitude.required' => 'Lokasi tidak terbaca.',
            'latitude.numeric' => 'Lokasi tidak valid.',
            'latitude.between' => 'Lokasi di luar jangkauan.',
            'longitude.required' => 'Lokasi tidak terbaca.',
            'longitude.numeric' => 'Lokasi tidak valid.',
            'longitude.between' => 'Lokasi di luar jangkauan.',
        ];
    }
}
