<?php

namespace JutForm\Controllers;

use JutForm\Core\Database;
use JutForm\Core\QueueService;
use JutForm\Core\RedisClient;
use JutForm\Core\Request;
use JutForm\Core\RequestContext;
use JutForm\Core\Response;
use JutForm\Models\Form;
use JutForm\Models\FormResource;
use JutForm\Models\KeyValueStore;
use JutForm\Models\Submission;
use JutForm\Models\User;
use JutForm\Services\ExternalApiService;

class FormController
{
    public function index(Request $request): void
    {
        $uid = RequestContext::$currentUserId;
        if ($uid === null) {
            Response::error('Unauthorized', 401);
        }
        $forms = Form::findByUser($uid);
        // TICKET-009: Önceden form başına 2 submission + 1 user sorgusu (N+1).
        $formIds = array_map(static fn(array $f): int => (int) $f['id'], $forms);
        $statsByForm = Submission::aggregateStatsByFormIds($formIds);
        $ownerRow = User::find($uid) ?? [];
        $ownerDisplay = $ownerRow['display_name'] ?? $ownerRow['username'] ?? '';
        $out = [];
        foreach ($forms as $f) {
            $formId = (int) $f['id'];
            $stats = $statsByForm[$formId] ?? ['count' => 0, 'latest' => null];
            $out[] = [
                'id' => $formId,
                'title' => $f['title'],
                'status' => $f['status'],
                'submission_count' => $stats['count'],
                'last_submission_at' => $stats['latest'],
                'owner_display_name' => $ownerDisplay,
            ];
        }
        Response::json(['forms' => $out]);
    }

    public function create(Request $request): void
    {
        $uid = RequestContext::$currentUserId;
        if ($uid === null) {
            Response::error('Unauthorized', 401);
        }
        $body = $request->jsonBody();
        $title = trim((string) ($body['title'] ?? ''));
        if ($title === '') {
            Response::error('title is required', 400);
        }
        $id = Form::create([
            'user_id' => $uid,
            'title' => $title,
            'description' => $body['description'] ?? '',
            'status' => $body['status'] ?? 'draft',
            'fields_json' => is_string($body['fields_json'] ?? null) ? $body['fields_json'] : json_encode($body['fields'] ?? []),
        ]);
        QueueService::dispatch('form_setup', ['form_id' => $id]);
        Response::json(['id' => $id, 'status' => 'created'], 201);
    }

    public function show(Request $request, string $id): void
    {
        $this->loadFormOrFail($id, false);
    }

    public function edit(Request $request, string $id): void
    {
        $this->loadFormOrFail($id, true);
    }

    private function loadFormOrFail(string $id, bool $editMode): void
    {
        $uid = RequestContext::$currentUserId;
        if ($uid === null) {
            Response::error('Unauthorized', 401);
        }
        $form = Form::find((int) $id);
        if (!$form || (int) $form['user_id'] !== $uid) {
            Response::error('Not found', 404);
        }
        $resources = FormResource::forForm((int) $id);
        if (count($resources) === 0) {
            Response::error('Form setup incomplete', 404);
        }
        $settings = KeyValueStore::allForForm((int) $id);
        $payload = [
            'form' => $form,
            'settings' => $settings,
            'resources' => $resources,
            'mode' => $editMode ? 'edit' : 'view',
        ];
        Response::json($payload);
    }

    public function update(Request $request, string $id): void
    {
        $uid = RequestContext::$currentUserId;
        if ($uid === null) {
            Response::error('Unauthorized', 401);
        }
        $form = Form::find((int) $id);
        if (!$form || (int) $form['user_id'] !== $uid) {
            Response::error('Not found', 404);
        }
        $body = $request->jsonBody();
        $update = [];
        foreach (['title', 'description', 'status', 'fields_json'] as $k) {
            if (array_key_exists($k, $body)) {
                $update[$k] = $body[$k];
            }
        }
        if ($update !== []) {
            Form::update((int) $id, $update);
        }
        if (isset($body['settings']) && is_array($body['settings'])) {
            foreach ($body['settings'] as $sk => $sv) {
                // TICKET-003: Normalize bool-like values (PHP bool, 1/0, "true"/"false")
                // so KeyValueStore persists 'true'/'false' as getBool() expects.
                $normalized = self::normalizeBoolSetting($sv);
                KeyValueStore::set((int) $id, (string) $sk, $normalized);
            }
        }
        Response::json(['ok' => true]);
    }

    private static function normalizeBoolSetting(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === 1 || $value === 0) {
            return $value === 1 ? 'true' : 'false';
        }
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if ($lower === 'true' || $lower === '1') {
                return 'true';
            }
            if ($lower === 'false' || $lower === '0') {
                return 'false';
            }
        }

        return is_string($value) ? $value : json_encode($value);
    }

    public function analytics(Request $request): void
    {
        $uid = RequestContext::$currentUserId;
        if ($uid === null) {
            Response::error('Unauthorized', 401);
        }

        // TICKET-009: Analytics upstream 3-8 sn gecikme yapıyor.
        // Redis cache ile dakikada bir upstream çağrılır; diğer istekler cache'ten döner.
        $cacheKey = 'analytics_aggregate';
        try {
            $redis = RedisClient::getInstance();
            $cached = $redis->get($cacheKey);
            if ($cached !== false && $cached !== null) {
                $data = json_decode((string) $cached, true) ?? [];
                Response::json(['analytics' => $data, 'user_id' => $uid, 'cached' => true]);
            }
            $data = ExternalApiService::fetchAnalyticsAggregate();
            $redis->setex($cacheKey, 60, json_encode($data, JSON_UNESCAPED_UNICODE));
        } catch (\RedisException) {
            $data = ExternalApiService::fetchAnalyticsAggregate();
        }

        Response::json(['analytics' => $data, 'user_id' => $uid, 'cached' => false]);
    }
}
