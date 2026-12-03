<?php

namespace App\Services\AiDraft;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A failure of the drafting feature, already shaped for the client: stable `code`, short Arabic `message`, HTTP status.
 * Never carries (or logs) anything the provider said: the message is always one of the fixed texts below.
 */
class AiDraftException extends RuntimeException
{
    public const DISABLED = 'ai_draft_disabled';

    public const THROTTLED = 'ai_draft_throttled';

    public const UNAVAILABLE = 'ai_unavailable';

    public const INVALID_OUTPUT = 'ai_invalid_output';

    public const TIMEOUT = 'ai_timeout';

    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        public readonly ?int $retryAfter = null,
        /** Metadata for the log only (never rendered): the provider's HTTP status and its short error.type token. */
        public readonly ?int $httpStatus = null,
        public readonly ?string $providerErrorType = null,
    ) {
        parent::__construct($message);
    }

    public static function disabled(): self
    {
        return new self(self::DISABLED, 'ميزة الصياغة بالذكاء الاصطناعي غير مفعّلة حاليًا.', 403);
    }

    public static function throttled(int $retryAfter): self
    {
        return new self(self::THROTTLED, 'وصلت إلى الحد المسموح لطلبات الصياغة. حاول لاحقًا.', 429, max(1, $retryAfter));
    }

    public static function unavailable(?int $httpStatus = null, ?string $providerErrorType = null): self
    {
        return new self(self::UNAVAILABLE, 'تعذّر الوصول إلى خدمة الصياغة الآن. يمكنك المتابعة وحفظ طلبك كما هو.', 502, null, $httpStatus, $providerErrorType);
    }

    public static function invalidOutput(): self
    {
        return new self(self::INVALID_OUTPUT, 'لم نتمكن من إنتاج صياغة صالحة هذه المرة. حاول مرة أخرى أو تابع بنصك.', 502);
    }

    public static function timeout(): self
    {
        return new self(self::TIMEOUT, 'استغرقت الصياغة وقتًا أطول من المتوقع. حاول مرة أخرى أو تابع بنصك.', 504);
    }

    /** Rendered by Laravel for this exception wherever it is thrown (also from a FormRequest). */
    public function render(Request $request): JsonResponse
    {
        $body = ['success' => false, 'code' => $this->errorCode, 'message' => $this->getMessage()];
        $headers = [];
        if ($this->retryAfter !== null) {
            $body['retry_after'] = $this->retryAfter;
            $headers['Retry-After'] = $this->retryAfter;
        }

        return response()->json($body, $this->status, $headers);
    }

    /** Expected, already-classified outcome: no stack trace in the error log. */
    public function report(): bool
    {
        return true;
    }
}
