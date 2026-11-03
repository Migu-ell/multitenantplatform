<?php

declare(strict_types=1);

namespace App\Http\Requests\SuperAdmin;

final class SendAdministratorEmailCodeRequest extends UpdateAdministratorEmailRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['challenge_id'], $rules['code']);

        return $rules;
    }
}
