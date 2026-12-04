<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\Portal;
use Illuminate\Validation\Rule;

class LoginRequest extends ApiFormRequest
{
    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => 'required|email',
            'password' => 'required|string',
            // Os slugs vêm do enum, e não escritos aqui: era a segunda lista a manter em dia, e
            // quem a esquecesse faria a API recusar com 422 um portal que o web já abre.
            'portal' => ['nullable', Rule::in(Portal::slugs())],
        ];
    }
}
