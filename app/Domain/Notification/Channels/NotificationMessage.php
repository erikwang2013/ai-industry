<?php

namespace App\Domain\Notification\Channels;

use App\Models\NotificationOutbox;

/**
 * Immutable delivery payload handed to a channel adapter.
 */
readonly class NotificationMessage
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public int $outboxId,
        public int $tenantId,
        public string $recipientType,
        public int $recipientId,
        public string $ruleId,
        public string $templateCode,
        public string $title,
        public string $body,
        public array $data = [],
    ) {}

    public static function fromOutbox(NotificationOutbox $row): self
    {
        $payload = $row->payload;
        $data = is_array($payload['vars'] ?? null) ? $payload['vars'] : [];
        $url = $payload['url'] ?? null;

        if (is_string($url) && $url !== '') {
            $data['url'] = $url;
            $data['link'] = $url;
        }

        return new self(
            outboxId: (int) $row->id,
            tenantId: (int) $row->tenant_id,
            recipientType: (string) $row->recipient_type,
            recipientId: (int) $row->recipient_id,
            ruleId: (string) $row->rule_id,
            templateCode: (string) $row->template_code,
            title: is_string($payload['title'] ?? null) ? $payload['title'] : '',
            body: is_string($payload['body'] ?? null) ? $payload['body'] : '',
            data: $data,
        );
    }
}
