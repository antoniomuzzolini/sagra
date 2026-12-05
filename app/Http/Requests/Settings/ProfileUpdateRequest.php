<?php

namespace App\Http\Requests\Settings;

use App\Models\Person;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Emails are stored lower-case (see Person); normalise before the unique
     * check compares against the stored value.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->email)) {
            $this->merge(['email' => mb_strtolower(trim($this->email))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => array_filter([
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                // Deleted people don't hold a contact (D34), as at the
                // other entries.
                Rule::unique('people', 'email')
                    ->where('tenant_id', $this->user()->tenant_id)
                    ->ignore($this->user()->id)
                    ->withoutTrashed(),
                // An account's email is its login, unique across tenants.
                $this->user()->password ? Person::uniqueAccountEmailRule($this->user()) : null,
            ]),
        ];
    }
}
