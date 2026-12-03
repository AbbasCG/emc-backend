<?php

namespace App\Http\Requests\AiDraft;

class AiDraftTaskRequest extends AiDraftRequest
{
    public function kind(): string
    {
        return 'task';
    }
}
