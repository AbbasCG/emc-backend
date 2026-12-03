<?php

namespace App\Http\Requests\AiDraft;

use App\Services\AiDraft\AiDraftException;
use App\Services\AiDraft\AiDraftImage;
use App\Services\AiDraft\AiDraftText;
use App\Services\AiDraft\AiDraftService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;

/**
 * Shared input rules of the two draft endpoints: `text` (required) and ONE optional `image`, judged by its real bytes.
 * Order of answers: feature off (403) before anything else, then validation (422), so a bad request never reaches the provider.
 */
abstract class AiDraftRequest extends FormRequest
{
    private ?AiDraftImage $validImage = null;

    private ?string $cleanText = null;

    abstract public function kind(): string;

    public function authorize(): bool
    {
        if (! AiDraftService::isAvailable()) {
            throw AiDraftException::disabled();
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:' . (int) config('ai_draft.limits.max_text_chars')],
            // Exactly one uploaded file. Each failure has its own short message: several files, a file PHP refused (upload_max_filesize /
            // post_max_size), or something that is not a file at all. What the file really is gets judged from its bytes in after().
            'image' => ['nullable', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_array($value)) {
                    $fail('أرسل صورة واحدة فقط.');
                } elseif (! $value instanceof UploadedFile) {
                    $fail('أرسل صورة صالحة.');
                } elseif (! $value->isValid()) {
                    $fail('حجم الصورة أكبر من الحد المسموح للرفع.');
                }
            }],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'text.required' => 'اكتب النص المراد تحسينه.',
            'text.string' => 'النص غير صالح.',
            'text.max' => 'النص أطول من الحد المسموح (' . (int) config('ai_draft.limits.max_text_chars') . ' حرفًا).',
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (\Illuminate\Validation\Validator $validator): void {
            $this->checkText($validator);

            $file = $this->file('image');
            if (! $file instanceof UploadedFile || $validator->errors()->has('image')) {
                return;
            }
            $result = AiDraftImage::fromUpload($file);
            if (is_string($result)) {
                $validator->errors()->add('image', $result);
            } else {
                $this->validImage = $result;
            }
        }];
    }

    public function draftImage(): ?AiDraftImage
    {
        return $this->validImage;
    }

    /** The text that goes to the model: valid UTF-8, invisible characters removed, trimmed (set by the validation hook). */
    public function draftText(): string
    {
        return $this->cleanText ?? '';
    }

    private function checkText(\Illuminate\Validation\Validator $validator): void
    {
        if ($validator->errors()->has('text')) {
            return;
        }
        $raw = (string) $this->input('text');
        if (! AiDraftText::isValidUtf8($raw)) {
            $validator->errors()->add('text', 'النص يحتوي على ترميز غير صالح.');

            return;
        }
        $clean = AiDraftText::clean($raw);
        if ($clean === '') {
            $validator->errors()->add('text', 'اكتب النص المراد تحسينه.');

            return;
        }
        if (mb_strlen($clean) > (int) config('ai_draft.limits.max_text_chars')) {
            $validator->errors()->add('text', 'النص أطول من الحد المسموح (' . (int) config('ai_draft.limits.max_text_chars') . ' حرفًا).');

            return;
        }
        $this->cleanText = $clean;
    }

    public function category(): ?string
    {
        return null;
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'code' => 'validation_failed',
            'message' => (string) $validator->errors()->first(),
            'errors' => $validator->errors(),
        ], 422));
    }
}
