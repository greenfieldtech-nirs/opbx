<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ExtensionType;
use App\Enums\VoicemailStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Voicemail\UpdateVoicemailMessageRequest;
use App\Http\Resources\VoicemailMessageResource;
use App\Models\Extension;
use App\Models\User;
use App\Models\VoicemailMessage;
use App\Services\Voicemail\VoicemailAccess;
use App\Services\Voicemail\VoicemailEraser;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Voicemail messages of the signed-in user (ADR-0007). Messages are looked up only through
 * VoicemailAccess, never by route-model binding.
 */
class VoicemailMessageController extends Controller implements HasMiddleware
{
    private const PER_PAGE = 50;

    public function __construct(
        private readonly VoicemailAccess $access,
        private readonly VoicemailEraser $eraser
    ) {}

    /**
     * The one refusal for every action, ahead of validation and of any lookup (SR-29). It reads the
     * request's user: a user fetched again from the database has lost the operating-as flag.
     */
    public static function middleware(): array
    {
        return [
            function (Request $request, Closure $next) {
                $user = $request->user();

                if (! $user instanceof User || $user->isOperateAsEffective || ! $user->isActive()) {
                    return response()->json(['message' => 'You do not have permission to access voicemail messages.'], 403);
                }

                return $next($request);
            },
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $page = $this->access->query($user)
            ->with('extension')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return response()->json([
            'data' => VoicemailMessageResource::collection($page->items()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'total' => $page->total(),
                'new_count' => $this->access->query($user)->whereNull('heard_at')->count(),
            ],
            'mailbox' => $this->mailbox($user),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $message = $this->find($request, $id);

        return $message === null ? $this->notFound() : $this->message($message);
    }

    public function update(UpdateVoicemailMessageRequest $request, string $id): JsonResponse
    {
        $message = $this->find($request, $id);

        if ($message === null) {
            return $this->notFound();
        }

        $message->heard_at = $request->validated('state') === 'heard' ? ($message->heard_at ?? now()) : null;
        $message->save();

        return $this->message($message);
    }

    public function destroy(Request $request, string $id): JsonResponse|Response
    {
        $message = $this->find($request, $id);

        if ($message === null) {
            return $this->notFound();
        }

        $this->eraser->erase($message);

        return response()->noContent();
    }

    public function audio(Request $request, string $id): JsonResponse|StreamedResponse
    {
        $message = $this->find($request, $id);

        if ($message === null) {
            return $this->notFound();
        }

        if ($message->status === VoicemailStatus::UNAVAILABLE) {
            return $this->error('audio_unavailable', 'The audio of this message is not available.', 409);
        }

        // The disk returns null instead of throwing (SR-41).
        $stream = Storage::disk('recordings')->readStream($message->storage_path);

        if ($stream === null) {
            Log::warning('Voicemail audio could not be read', ['voicemail_message_id' => $message->id]);

            return $this->error('audio_storage_error', 'The audio could not be read. Try again.', 503);
        }

        // The GET route also answers HEAD, which returns no audio.
        if ($request->isMethod('GET') && $message->heard_at === null) {
            $message->heard_at = now();
            $message->save();
        }

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            // Only ever an audio type, whatever the row says (SR-36).
            'Content-Type' => $message->mime_type === 'audio/wav' ? 'audio/wav' : 'audio/mpeg',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function find(Request $request, string $id): ?VoicemailMessage
    {
        return $this->access->query($request->user())->with('extension')->find($id);
    }

    /**
     * What the page needs to explain an empty list.
     *
     * @return array{extensions: mixed, unassigned_voicemail: ?bool}
     */
    private function mailbox(User $user): array
    {
        $extensions = Extension::query()->where('organization_id', $user->organization_id);

        return [
            'extensions' => (clone $extensions)
                ->where('type', ExtensionType::USER)
                ->where('user_id', $user->id)
                ->orderBy('extension_number')
                ->get(['id', 'extension_number', 'voicemail_enabled']),
            'unassigned_voicemail' => $user->isOwner() || $user->isPBXAdmin()
                ? (clone $extensions)
                    ->where('voicemail_enabled', true)
                    ->where(fn ($unassigned) => $unassigned->where('type', '!=', ExtensionType::USER)->orWhereNull('user_id'))
                    ->exists()
                : null,
        ];
    }

    private function message(VoicemailMessage $message): JsonResponse
    {
        return response()->json(['data' => new VoicemailMessageResource($message)]);
    }

    /** One body for every reason, so that nothing hints at a message the caller may not hear. */
    private function notFound(): JsonResponse
    {
        return $this->error('voicemail_message_not_found', 'This message is not available.', 404);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message, 'details' => null]], $status);
    }
}
