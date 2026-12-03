<?php

namespace App\Http\Requests\InstructorInvitation;

use Illuminate\Foundation\Http\FormRequest;

/** The public page asking whether its link can still be used. The token travels in the BODY only. */
class InspectInstructorInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return ['token' => ['required', 'string', 'max:200']];
    }
}
