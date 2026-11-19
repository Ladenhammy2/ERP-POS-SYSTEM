<?php

namespace Modules\Assistant\Http\Controllers;

use App\Http\Controllers\HRMbot\PayslipController;
use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\Payslip;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Modules\Assistant\Models\AssistantConversation;
use Modules\Assistant\Support\AssistantService;
use Throwable;

class AssistantController extends Controller
{
    public function confirmUserCreation(Request $request): JsonResponse
    {
        return \Modules\Assistant\Support\ToolCatalog::completeUserCreation($request);
    }

    public function ask(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'question' => ['required', 'string', 'min:2', 'max:'.(int) config('assistant.question_max', 2000)],
            'conversation_id' => ['nullable', 'integer', 'min:1'],
            'context' => ['nullable', 'array'],
            'context.pending_offline_sales' => ['nullable', 'integer', 'min:0'],
            'context.history' => ['nullable', 'array', 'max:12'],
            'context.history.*.role' => ['nullable', 'in:user,assistant'],
            'context.history.*.text' => ['nullable', 'string', 'max:2000'],
        ]);

        // Resolve the chat up-front: company-scoped via BelongsToCompany,
        // user-scoped here. 404, not 403 — don't leak another user's chat.
        $conversation = null;
        if (! empty($validated['conversation_id'])) {
            $conversation = AssistantConversation::query()
                ->where('user_id', $request->user()->id)
                ->find($validated['conversation_id']);
            if (! $conversation) {
                return response()->json(['message' => 'Chat not found.'], 404);
            }
        }

        $context = $validated['context'] ?? [];
        if ($conversation) {
            // Persisted chat: server-side history is authoritative — the
            // client can never smuggle a fabricated transcript into it.
            $context['history'] = $conversation->messages()
                ->latest('id')
                ->limit(12)
                ->get(['role', 'content'])
                ->reverse()
                ->map(fn ($m) => ['role' => $m->role, 'text' => $m->content])
                ->values()
                ->all();
        }

        $service = AssistantService::make();
        if (! $service->configured()) {
            $env = config('assistant.driver', 'groq') === 'gemini' ? 'GEMINI_API_KEY' : 'ASSISTANT_API_KEY';
            return response()->json([
                'message' => "The AI assistant is not configured yet — an admin needs to set {$env} in the server .env.",
            ], 503);
        }

        // First send lazily creates the conversation — no empty chats in
        // the sidebar. Title = the question that started it.
        if (! $conversation) {
            $conversation = AssistantConversation::create([
                'user_id' => $request->user()->id,
                'title' => mb_strimwidth($validated['question'], 0, 60, '…'),
            ]);
        }

        // The user's turn is persisted BEFORE the model runs — a 502 never
        // swallows a question; on reload it still sits in the chat.
        $conversation->messages()->create([
            'role' => 'user',
            'content' => $validated['question'],
        ]);

        try {
            $result = $service->ask($request->user(), $validated['question'], $context);
        } catch (Throwable $e) {
            Log::warning('Assistant ask failed: '.$e->getMessage());
            return response()->json([
                'message' => 'The assistant could not answer right now — '.$e->getMessage(),
                'conversation_id' => $conversation->id,
            ], 502);
        }

        // Assistant turn: answer text + everything the UI needs to replay
        // the rich render (tables/actions/flows/diagrams) on reopen.
        $conversation->messages()->create([
            'role' => 'assistant',
            'content' => $result['answer'],
            'meta' => [
                'tables' => $result['tables'] ?? [],
                'actions' => $result['actions'] ?? [],
                'flows' => $result['flows'] ?? [],
                'diagrams' => $result['diagrams'] ?? [],
                'tools_used' => $result['tools_used'] ?? [],
            ],
        ]);

        return response()->json(['data' => $result + [
            'conversation_id' => $conversation->id,
            'title' => $conversation->title,
        ]]);
    }

    public function conversations(Request $request): JsonResponse
    {
        $conversations = AssistantConversation::query()
            ->where('user_id', $request->user()->id)
            ->latest('updated_at')
            ->paginate(30, ['id', 'title', 'updated_at']);

        return response()->json($conversations);
    }

    public function show(Request $request, int $conversation): JsonResponse
    {
        $conv = $this->findOwned($request, $conversation);

        $messages = $conv->messages()->oldest('id')->get()
            ->map(fn ($m) => [
                'id' => $m->id,
                'role' => $m->role,
                'text' => $m->content,
                'tables' => $m->meta['tables'] ?? [],
                'actions' => $m->meta['actions'] ?? [],
                'flows' => $m->meta['flows'] ?? [],
                'diagrams' => $m->meta['diagrams'] ?? [],
                'created_at' => $m->created_at,
            ]);

        return response()->json(['data' => [
            'id' => $conv->id,
            'title' => $conv->title,
            'messages' => $messages,
        ]]);
    }

    public function update(Request $request, int $conversation): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:120'],
        ]);

        $conv = $this->findOwned($request, $conversation);
        $conv->update(['title' => trim($validated['title'])]);

        return response()->json(['data' => ['id' => $conv->id, 'title' => $conv->title]]);
    }

    public function destroy(Request $request, int $conversation): JsonResponse
    {
        $this->findOwned($request, $conversation)->delete();

        return response()->json(['message' => 'Chat deleted.']);
    }

    /**
     * Short-lived signed payslip PDF link (signed middleware verifies the
     * signature + expiry). Access mirrors payslip_pdf_link: payroll print
     * permission, or the employee viewing their own slip. Every download is
     * audit-logged before delegating to the real PDF renderer.
     */
    public function payslipPdf(Request $request, Payslip $payslip)
    {
        $user = $request->user();
        $own = $payslip->employee && (int) $payslip->employee->user_id === (int) $user->id;
        if (! $own && ! $user->hasPermission(['payslip.print', 'payslip.manage'])) {
            abort(403);
        }

        AuditLog::create([
            'company_id' => $payslip->company_id,
            'user_id' => $user->id,
            'module' => 'payslip',
            'action' => 'pdf_downloaded',
            'subject_type' => 'Payslip',
            'subject_id' => $payslip->id,
            'subject_name' => $payslip->payslip_number,
            'description' => "Payslip \"{$payslip->payslip_number}\" PDF downloaded via assistant link",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return app(PayslipController::class)->pdf($payslip);
    }

    private function findOwned(Request $request, int $id): AssistantConversation
    {
        // Company scope comes from the model's global scope; user scope here.
        return AssistantConversation::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);
    }
}
