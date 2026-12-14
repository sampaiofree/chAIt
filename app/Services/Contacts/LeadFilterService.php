<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use App\Models\Workspace;
use App\Services\Flows\FlowExecutionManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class LeadFilterService
{
    public function validate(Workspace $workspace, array $input): array
    {
        return Validator::make($input, [
            'version' => 'sometimes|integer|in:1', 'search' => 'nullable|string|max:255',
            'tag_ids' => 'sometimes|array|max:50', 'tag_ids.*' => ['integer', Rule::exists('tags', 'id')->where('workspace_id', $workspace->id)],
            'tag_mode' => 'nullable|in:and,or', 'untagged' => 'nullable|boolean',
            'window_24h' => 'sometimes|in:all,active,inactive',
            'attendance' => 'sometimes|in:all,open,not_open',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from', 'order' => 'nullable|in:asc,desc',
            'combine' => 'sometimes|in:and,or', 'criteria' => 'sometimes|array|max:50',
            'criteria.*' => 'array:field,operator,value,field_id',
            'criteria.*.field' => 'required|in:tag,custom,created_at,last_seen_at,human,active_flow',
            'criteria.*.operator' => 'required|in:has,not_has,equals,contains,after,before',
            'criteria.*.value' => 'required|string|max:4000',
            'criteria.*.field_id' => ['nullable', 'integer', Rule::exists('contact_custom_fields', 'id')->where('workspace_id', $workspace->id)->where('type', 'text')],
        ])->after(function ($validator) use ($input, $workspace) {
            if (! is_array($input['criteria'] ?? [])) {
                return;
            }
            foreach ($input['criteria'] ?? [] as $i => $c) {
                if (! is_array($c)) {
                    continue;
                }
                $field = $c['field'] ?? '';
                $op = $c['operator'] ?? '';
                $value = $c['value'] ?? null;
                $allowed = match ($field) {
                    'tag','human','active_flow' => ['has', 'not_has'], 'custom' => ['equals', 'contains'], default => ['after', 'before']
                };
                $valid = in_array($op, $allowed, true);
                if ($field === 'tag') {
                    $valid = $valid && is_scalar($value) && $workspace->tags()->whereKey($value)->exists();
                }
                if ($field === 'custom') {
                    $valid = $valid && ! empty($c['field_id']);
                }
                if (in_array($field, ['created_at', 'last_seen_at'])) {
                    $valid = $valid && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) && strtotime($value) !== false;
                }
                if (! $valid) {
                    $validator->errors()->add("criteria.$i", 'Critério inválido para o campo selecionado.');
                }
            }
        })->validate() + ['version' => 1];
    }

    public function query(Workspace $workspace, array $data): Builder
    {
        $q = Contact::where('workspace_id', $workspace->id);
        if (in_array($data['attendance'] ?? 'all', ['open', 'not_open'], true)) {
            $method = $data['attendance'] === 'open' ? 'whereHas' : 'whereDoesntHave';
            $q->$method('threads', fn ($q) => $q->where('workspace_id', $workspace->id)
                ->whereIn('status', ['open', 'in_progress'])->whereNotNull('human_opened_at'));
        }
        if (in_array($data['window_24h'] ?? 'all', ['active', 'inactive'], true)) {
            $method = $data['window_24h'] === 'active' ? 'whereHas' : 'whereDoesntHave';
            $q->$method('threads', fn ($q) => $q->where('workspace_id', $workspace->id)
                ->where('last_inbound_at', '>', now()->utc()->subHours(24)));
        }
        if ($search = trim($data['search'] ?? '')) {
            $q->where(function ($q) use ($search) {
                $q->where('display_name', 'ilike', '%'.$search.'%');
                $digits = preg_replace('/\D/', '', $search);
                if ($digits !== '') {
                    foreach (app(ContactPhoneIdentity::class)->variants($digits) as $variant) {
                        $q->orWhere('phone', 'like', '%'.$variant.'%');
                    }
                }
            });
        }
        if (($data['tag_ids'] ?? []) || ($data['untagged'] ?? false)) {
            $q->where(function ($q) use ($data) {
                $ids = $data['tag_ids'] ?? [];
                if ($ids) {
                    if (($data['tag_mode'] ?? 'or') === 'and') {
                        $q->where(function ($q) use ($ids) {
                            foreach ($ids as $id) {
                                $q->whereHas('tags', fn ($q) => $q->where('tags.id', $id));
                            }
                        });
                    } else {
                        $q->whereHas('tags', fn ($q) => $q->whereIn('tags.id', $ids));
                    }
                }
                if ($data['untagged'] ?? false) {
                    $ids ? $q->orWhereDoesntHave('tags') : $q->whereDoesntHave('tags');
                }
            });
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            if ($data[$key] ?? null) {
                $date = Carbon::parse($data[$key], $workspace->timezone ?: 'UTC');
                $q->where('created_at', $op, $key === 'from' ? $date->startOfDay()->utc() : $date->endOfDay()->utc());
            }
        }
        $q->where(function ($q) use ($workspace, $data) {
            foreach ($data['criteria'] ?? [] as $c) {
                $method = ($data['combine'] ?? 'and') === 'or' ? 'orWhere' : 'where';
                $q->$method(function ($q) use ($workspace, $c) {
                    $op = $c['operator'];
                    if ($c['field'] === 'tag') {
                        $method = $op === 'has' ? 'whereHas' : 'whereDoesntHave';
                        $q->$method('tags', fn ($q) => $q->where('tags.workspace_id', $workspace->id)->where('tags.id', $c['value'])->where('contact_tag.workspace_id', $workspace->id));
                    } elseif ($c['field'] === 'custom') {
                        $q->whereHas('customFieldValues', fn ($q) => $q->where('workspace_id', $workspace->id)->where('field_id', $c['field_id'])->where('value', $op === 'equals' ? '=' : 'ilike', $op === 'equals' ? $c['value'] : '%'.$c['value'].'%'));
                    } elseif (in_array($c['field'], ['created_at', 'last_seen_at'])) {
                        $date = Carbon::parse($c['value'], $workspace->timezone ?: 'UTC');
                        $q->where($c['field'], $op === 'after' ? '>=' : '<=', $op === 'after' ? $date->startOfDay()->utc() : $date->endOfDay()->utc());
                    } else {
                        $method = $op === 'has' ? 'whereExists' : 'whereNotExists';
                        $table = $c['field'] === 'human' ? 'threads' : 'flow_executions';
                        $q->$method(function ($q) use ($table, $workspace) {
                            $q->selectRaw('1')->from($table)->whereColumn($table.'.contact_id', 'contacts.id')->where($table.'.workspace_id', $workspace->id);
                            if ($table === 'threads') {
                                $q->whereIn('status', ['open', 'in_progress'])->whereNotNull('human_opened_at');
                            } else {
                                $q->whereIn('status', FlowExecutionManager::ACTIVE);
                            }
                        });
                    }
                });
            }
        });

        return $q;
    }

    public function catalog(Workspace $workspace): array
    {
        return ['tags' => $workspace->tags()->orderBy('name')->get(['id', 'name', 'color']), 'fields' => $workspace->contactCustomFields()->where('type', 'text')->orderBy('name')->get(['id', 'name'])];
    }
}
