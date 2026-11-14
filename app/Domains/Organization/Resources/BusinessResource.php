<?php

namespace App\Domains\Organization\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class BusinessResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     */
    public function toArray(Request $request): array
    {
        return [

            'id' => $this->id,

            'business_type_id' => $this->business_type_id,

            'name' => $this->name,

            'logo' => $this->logo
                ? Storage::disk('public')->url($this->logo)
                : null,

            'slug' => $this->slug,

            'phone' => $this->phone,

            'address' => $this->address,

            'city' => $this->city,

            'state' => $this->state,

            'email' => $this->email,

            'website' => $this->website,

            'registration_number' => $this->registration_number,

            'tax_number' => $this->tax_number,

            'default_country' => $this->default_country,

            'currency' => $this->currency,

            'timezone' => $this->timezone,

            'status' => $this->status,

            'vat_enabled' => (bool) $this->vat_enabled,

            'created_at' => $this->created_at,
        ];
    }
}
