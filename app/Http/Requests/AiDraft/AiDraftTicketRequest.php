<?php

namespace App\Http\Requests\AiDraft;

class AiDraftTicketRequest extends AiDraftRequest
{
    public function kind(): string
    {
        return 'ticket';
    }

    public function rules(): array
    {
        return parent::rules() + ['category' => ['nullable', 'in:OLD_ISSUE,NEW_SUGGESTION']];
    }

    public function messages(): array
    {
        return parent::messages() + ['category.in' => 'تصنيف التذكرة غير صالح.'];
    }

    public function category(): ?string
    {
        $c = $this->validated('category');

        return is_string($c) && $c !== '' ? $c : null;
    }
}
