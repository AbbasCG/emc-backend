<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AiDraft\AiDraftRequest;
use App\Http\Requests\AiDraft\AiDraftTaskRequest;
use App\Http\Requests\AiDraft\AiDraftTicketRequest;
use App\Services\AiDraft\AiDraftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «صياغة بالذكاء الاصطناعي» for the ticket and task create forms. Independent of saving: it never reads or writes a ticket or task.
 * Ticket drafts: any authenticated user (like ticket creation). Task drafts: tasks.create (route middleware).
 */
class AiDraftController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => AiDraftService::status($request->user())]);
    }

    public function ticket(AiDraftTicketRequest $request, AiDraftService $drafts): JsonResponse
    {
        return $this->respond($request, $drafts);
    }

    public function task(AiDraftTaskRequest $request, AiDraftService $drafts): JsonResponse
    {
        return $this->respond($request, $drafts);
    }

    private function respond(AiDraftRequest $request, AiDraftService $drafts): JsonResponse
    {
        $result = $drafts->draft($request->kind(), $request->user(), $request->draftText(), $request->category(), $request->draftImage());

        return response()->json(['success' => true, 'data' => $result]);
    }
}
