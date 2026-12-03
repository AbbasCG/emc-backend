<?php

namespace App\Http\Requests\InstructorInvitation;

use Illuminate\Foundation\Http\FormRequest;

/**
 * An email typed by staff to look up (POST {email}) or to invite (POST {email}). The permission is checked by the route and again by the
 * controller; this request only says what a valid address is.
 */
class InviteInstructorEmailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => trim($this->input('email'))]);
        }
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        // strict RFC syntax, and a real-looking domain (a dot in it): «a@localhost» or «a@b» is never invited
        return [
            'email'     => ['required', 'string', 'email:rfc,strict', 'max:255', 'regex:/^[^@\s]+@[^@\s.]+(\.[^@\s.]+)+$/'],
            // lookup only: the course the screen is on, so an open invitation is described only when it is on that course
            'course_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'email.required' => 'البريد الإلكتروني مطلوب.',
            'email.email'    => 'أدخل بريدًا إلكترونيًا صالحًا.',
            'email.max'      => 'البريد الإلكتروني طويل جدًا.',
            'email.regex'    => 'أدخل بريدًا إلكترونيًا صالحًا (نطاق كامل مثل name@example.com).',
        ];
    }
}
