<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class RegisterStoreRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'profile_picture' => 'nullable|image',
            'name' => 'required',
            // The project's own domain: a public sign-up as admin@ or
            // support@blukios.store (incident 2026-12-10) passes for staff.
            // strict: an RFC comment or a domain literal would hide the domain
            // from the pattern ("admin@(x)blukios.store", "admin@[blukios.store]").
            'email' => ['required', 'email:rfc,strict', 'unique:users', 'not_regex:/@([a-z0-9-]+\.)*blukios\.store$/i'],
            'password' => ['required', 'string', 'min:8', 'regex:/^(?=.*[A-Z])(?=.*[0-9]).+$/'],
            'role' => 'sometimes|in:buyer',
            'phone_number' => 'nullable|numeric|regex:/^08[0-9]{8,13}$/',
        ];
    }

    public function attributes(): array
    {
        return [
            'profile_picture' => 'Foto Profil',
            'name' => 'Nama',
            'email' => 'Email',
            'password' => 'Kata Sandi',
            'role' => 'Peran',
            'phone_number' => 'Nomor Telepon',
        ];
    }

    public function messages(): array
    {
        return [
            'password.regex' => 'Kata Sandi wajib mengandung minimal 1 huruf besar dan 1 angka.',
            'email.not_regex' => 'Email dengan domain blukios.store tidak bisa dipakai untuk mendaftar.',
        ];
    }
}
