<?php

namespace App\Services\Contacts;

use App\Models\Message;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use RuntimeException;

class LeadConversationExport
{
    public static function key(int $workspaceId, int $userId): string
    {
        return "lead-conversation-export:{$workspaceId}:{$userId}";
    }

    public static function directory(): string
    {
        return storage_path('app/private/lead-conversation-exports');
    }

    public static function path(string $id): string
    {
        return self::directory().'/'.$id.'.json';
    }

    public static function state(int $workspaceId, int $userId): array
    {
        $state = Cache::get(self::key($workspaceId, $userId), ['status' => 'idle']);
        if (in_array($state['status'], ['queued', 'processing'], true) && $state['requested_at'] < now()->subHour()->timestamp) {
            return ['status' => 'failed'];
        }
        if ($state['status'] === 'ready' && ! is_file(self::path($state['id']))) {
            return ['status' => 'idle'];
        }

        return $state;
    }

    public function write(Workspace $workspace, array $filters, string $path, array $period = []): void
    {
        File::ensureDirectoryExists(self::directory(), 0700);
        $stream = fopen($path, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Não foi possível criar a exportação.');
        }

        try {
            if (! chmod($path, 0600)) {
                throw new RuntimeException('Não foi possível proteger a exportação.');
            }
            $timezone = $workspace->timezone ?: 'UTC';
            $from = isset($period['message_from']) ? Carbon::parse($period['message_from'], $timezone)->startOfDay()->utc() : null;
            $until = isset($period['message_to']) ? Carbon::parse($period['message_to'], $timezone)->addDay()->startOfDay()->utc() : null;
            $firstLead = true;
            $this->append($stream, '[');
            app(LeadFilterService::class)->query($workspace, $filters)
                ->with(['tags' => fn ($query) => $query->where('tags.workspace_id', $workspace->id)->where('contact_tag.workspace_id', $workspace->id)])
                ->chunkById(200, function ($leads) use ($workspace, $stream, $from, $until, &$firstLead) {
                    $messages = $this->messages($workspace->id, $leads->modelKeys(), $from, $until);
                    foreach ($leads as $lead) {
                        $this->append($stream, ($firstLead ? '' : ',').substr($this->encode([
                            'lead_id' => $lead->id,
                            'nome' => $lead->display_name,
                            'etiquetas' => $lead->tags->pluck('name')->values()->all(),
                        ]), 0, -1).',"mensagens":[');
                        $firstLead = false;
                        $firstMessage = true;
                        while ($messages->valid() && (int) $messages->current()->contact_id === (int) $lead->id) {
                            $message = $messages->current();
                            $this->append($stream, ($firstMessage ? '' : ',').$this->encode([
                                'conversa_id' => $message->thread_id,
                                'data' => $message->sent_at->toISOString(),
                                'direcao' => $message->direction === 'outbound' ? 'enviada' : 'recebida',
                                'tipo' => $message->message_type,
                                'texto' => $message->body,
                                'status' => $message->lifecycle_status,
                                'arquivo' => $message->metadata['file_name'] ?? null,
                                'mime_type' => $message->metadata['mime_type'] ?? null,
                                'duracao_segundos' => $message->metadata['duration_seconds'] ?? null,
                            ]));
                            $firstMessage = false;
                            $messages->next();
                        }
                        $this->append($stream, ']}');
                    }
                });
            $this->append($stream, ']');
        } finally {
            fclose($stream);
        }
    }

    private function messages(int $workspaceId, array $contactIds, ?Carbon $from, ?Carbon $until): \Generator
    {
        $query = Message::query()->select('messages.*')
            ->join('threads', function ($join) {
                $join->on('threads.id', '=', 'messages.thread_id')
                    ->on('threads.workspace_id', '=', 'messages.workspace_id')
                    ->on('threads.contact_id', '=', 'messages.contact_id')
                    ->on('threads.uazapi_connection_id', '=', 'messages.uazapi_connection_id');
            })
            ->where('messages.workspace_id', $workspaceId)
            ->whereIn('messages.contact_id', $contactIds)
            ->whereNotNull('messages.sent_at')
            ->when($from, fn ($q) => $q->where('messages.sent_at', '>=', $from))
            ->when($until, fn ($q) => $q->where('messages.sent_at', '<', $until))
            ->whereIn('messages.lifecycle_status', ['inbound', 'sent', 'delivered', 'read', 'played'])
            ->orderBy('messages.contact_id')->orderBy('messages.sent_at')->orderBy('messages.id');
        $last = null;
        do {
            $page = clone $query;
            if ($last) {
                $page->whereRaw('(messages.contact_id, messages.sent_at, messages.id) > (?, ?, ?)', [
                    $last->contact_id, $last->getRawOriginal('sent_at'), $last->id,
                ]);
            }
            $rows = $page->limit(500)->get();
            foreach ($rows as $message) {
                yield $message;
            }
            $last = $rows->last();
        } while ($rows->count() === 500);
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function append($stream, string $value): void
    {
        if (fwrite($stream, $value) !== strlen($value)) {
            throw new RuntimeException('Não foi possível gravar a exportação.');
        }
    }

    public static function prune(): void
    {
        if (! is_dir(self::directory())) {
            return;
        }

        foreach (new \FilesystemIterator(self::directory(), \FilesystemIterator::SKIP_DOTS) as $file) {
            if ($file->isFile() && $file->getMTime() < now()->subDay()->timestamp) {
                File::delete($file->getPathname());
            }
        }
    }
}
