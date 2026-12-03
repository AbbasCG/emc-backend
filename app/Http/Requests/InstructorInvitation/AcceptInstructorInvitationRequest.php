<?php

namespace App\Http\Requests\InstructorInvitation;

use App\Services\AvatarService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * The invited person's profile and password (multipart, because of the optional photo). It mirrors today's instructor profile: a name, a
 * specialty (stored as the profile title), a bio and a photo, and the password rules of registration. The photo uses the SAME file rules
 * as every other account photo (AvatarService: a real jpg / png / webp image, 3 MB at most).
 *
 * A validation failure answers in the same shape as every other refusal of this endpoint: {success: false, code: 'validation_failed', message, errors}.
 */
class AcceptInstructorInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $clean = [];
        foreach (['name', 'title', 'bio'] as $field) {
            if (is_string($this->input($field))) {
                $clean[$field] = trim(strip_tags($this->input($field)));   // plain text: a profile never carries markup
            }
        }
        if ($clean !== []) {
            $this->merge($clean);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'token'    => ['required', 'string', 'max:200'],
            'name'     => ['required', 'string', 'min:2', 'max:255'],
            'title'    => ['required', 'string', 'min:2', 'max:255'],
            'bio'      => ['required', 'string', 'min:2', 'max:2000'],
            'image'    => AvatarService::OPTIONAL_RULES,
            'password' => ['required', 'string', 'min:8', 'max:128', 'confirmed'],
            // the same two confirmations a self-registration needs; the service records them (time and the version of the documents shown)
            'terms_accepted' => ['required', 'accepted'],
            'age_confirmed'  => ['required', 'accepted'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required'      => 'الاسم مطلوب.',
            'name.min'           => 'الاسم قصير جدًا.',
            'name.max'           => 'الاسم طويل جدًا (255 حرفًا كحد أقصى).',
            'title.required'     => 'التخصص أو المسمى مطلوب.',
            'title.max'          => 'التخصص طويل جدًا (255 حرفًا كحد أقصى).',
            'bio.required'       => 'النبذة التعريفية مطلوبة.',
            'bio.max'            => 'النبذة طويلة جدًا (2000 حرف كحد أقصى).',
            'image.image'        => 'الصورة يجب أن تكون ملف صورة صالحًا.',
            'image.mimes'        => 'نوع الصورة غير مدعوم؛ المسموح JPG أو PNG أو WEBP.',
            'image.max'          => 'حجم الصورة يتجاوز 3 ميغابايت.',
            'image.uploaded'     => 'تعذّر رفع الصورة. جرّب صورة أصغر.',
            'password.required'  => 'كلمة المرور مطلوبة.',
            'password.min'       => 'كلمة المرور يجب أن تكون 8 أحرف على الأقل.',
            'password.max'       => 'كلمة المرور طويلة جدًا.',
            'password.confirmed' => 'تأكيد كلمة المرور غير متطابق.',
            'token.required'     => 'رابط الدعوة غير صالح.',
            'terms_accepted.required' => 'يجب الموافقة على الشروط وسياسة الخصوصية للمتابعة.',
            'terms_accepted.accepted' => 'يجب الموافقة على الشروط وسياسة الخصوصية للمتابعة.',
            'age_confirmed.required'  => 'يجب تأكيد أن عمرك 16 سنة فأكثر، أو أن وليّ الأمر هو من يسجّل',
            'age_confirmed.accepted'  => 'يجب تأكيد أن عمرك 16 سنة فأكثر، أو أن وليّ الأمر هو من يسجّل',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'code'    => 'validation_failed',
            'message' => (string) $validator->errors()->first(),
            'errors'  => $validator->errors()->toArray(),
        ], 422));
    }
}
