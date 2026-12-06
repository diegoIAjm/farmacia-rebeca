<?php

namespace App\Http\Requests\Admin;

use App\Models\Role;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateUserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $targetUser = $this->route('user');
        $userId = $targetUser instanceof User ? $targetUser->id : ($targetUser ?? $this->user?->id);

        return [
            'nombre' => ['required', 'string', 'max:100'],
            'username' => [
                'required',
                'string',
                'min:3',
                'max:50',
                'regex:/^[a-zA-Z0-9._-]+$/',
                Rule::unique('users', 'username')->ignore($userId),
            ],
            'email' => [
                'nullable',
                'email',
                'max:150',
                Rule::unique('users', 'email')->ignore($userId),
            ],
            'password' => ['nullable', 'string', 'min:6'],
            'role_id' => ['required', 'exists:roles,id'],
            'sucursal_id' => ['nullable', 'exists:sucursales,id'],
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $currentUser = $this->user();

            if ($currentUser?->esSuperadmin() && ! $this->filled('sucursal_id') && Role::whereKey($this->input('role_id'))->value('nombre') !== 'superadmin') {
                $validator->errors()->add('sucursal_id', 'Asigna una sucursal: solo el superadmin trabaja sin sucursal.');
            }

            if ($currentUser && ! $currentUser->esSuperadmin()) {
                $roleId = $this->input('role_id');

                if ($roleId) {
                    $role = Role::find($roleId);

                    if ($role && ! in_array($role->nombre, ['cajero', 'farmaceutico'], true)) {
                        $validator->errors()->add(
                            'role_id',
                            'No tienes permisos para asignar este rol. Solo puedes asignar roles de cajero o farmacéutico.'
                        );
                    }
                }
            }
        });
    }

    /**
     * Custom message for validation rules.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'username.regex' => 'El nombre de usuario solo puede contener letras, números, puntos, guiones y guiones bajos.',
        ];
    }
}
