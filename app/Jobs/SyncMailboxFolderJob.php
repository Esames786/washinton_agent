<?php

namespace App\Jobs;

use App\EmailAccount;
use App\EmailFolder;
use App\EmailMessage;
use App\EmailMessageAttachment;
use App\Support\MailboxSent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Webklex\PHPIMAP\ClientManager;

class SyncMailboxFolderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int    $emailAccountId,
        public string $folderKey,
        public int    $limit = 200
    ) {}

    public function handle(): void
    {
        // The whole sync runs in one scheduler process: one fatal error stops every mailbox
        // after it. Head-room for decoding one message; never lowers a higher limit.
        $limit = ini_get('memory_limit');
        if ($limit !== '-1' && $this->bytes($limit) < 512 * 1024 * 1024) {
            @ini_set('memory_limit', '512M');
        }

        $acc = EmailAccount::find($this->emailAccountId);
        if (!$acc || $acc->status !== 'active') return;

        $folder = EmailFolder::where('email_account_id', $acc->id)->where('key', $this->folderKey)->first();
        if (!$folder) return;

        $client   = $this->imapClient($acc);
        $imapName = $this->resolveFolderName($client, $folder->key, $folder->imap_name);
        $folder->imap_name = $imapName;

        $f       = $client->getFolder($imapName);
        // Only UIDs the sync imported count: the CRM's own Sent rows used to set this to ~1.7
        // billion and block every later import (App\Support\MailboxSent).
        $lastUid = MailboxSent::lastImportedUid($folder->id);

        foreach ($this->newMessages($client, $f, $lastUid) as $uid => $item) {
            $m = $item['message'];

            [$fromEmail, $fromName] = $this->extractAddressData($m->getFrom());
            $toEmail   = $this->extractSingleEmail($m->getTo());
            $subject   = (string) ($m->getSubject() ?? '(no subject)');
            $dateAt    = now()->format('Y-m-d H:i:s');
            try { $dateAt = \Carbon\Carbon::parse((string) $m->getDate())->format('Y-m-d H:i:s'); } catch (\Throwable $e) {}

            $hasAttachments = false;
            $attachments    = collect();
            if ($item['body']) {
                try {
                    $attachments    = collect($m->getAttachments());
                    $hasAttachments = $attachments->count() > 0;
                } catch (\Throwable $e) {}
            } else {
                // Too big to download here; the mailbox screen reads its attachments live when opened.
                $hasAttachments = true;
            }

            $messageId = null;
            try { $messageId = (string) ($m->getMessageId() ?? null); } catch (\Throwable $e) {}

            // The server's copy of a mail sent from the CRM takes over the CRM's row (no duplicate).
            MailboxSent::adoptCrmCopy($folder->id, $uid, $messageId, $subject, $toEmail, $dateAt);

            $emailMessage = EmailMessage::updateOrCreate(
                ['email_folder_id' => $folder->id, 'uid' => $uid],
                [
                    'email_account_id' => $acc->id,
                    'message_id'       => $messageId,
                    'from_email'       => $fromEmail,
                    'from_name'        => $fromName,
                    'to_email'         => $toEmail,
                    'subject'          => $subject,
                    'date_at'          => $dateAt,
                    'seen'             => $m->hasFlag('Seen'),
                    'has_attachments'  => $hasAttachments,
                ]
            );

            EmailMessageAttachment::where('email_message_id', $emailMessage->id)->delete();

            if ($hasAttachments) {
                foreach ($attachments as $index => $attachment) {
                    $originalName = 'attachment_' . $index;
                    $mimeType     = 'application/octet-stream';
                    $size         = 0;
                    try { $originalName = $attachment->getName() ?: $originalName; } catch (\Throwable $e) {}
                    try { $mimeType     = $attachment->getMimeType() ?: $mimeType; } catch (\Throwable $e) {}
                    try { $size         = (int) ($attachment->getSize() ?? 0); } catch (\Throwable $e) {}

                    EmailMessageAttachment::create([
                        'email_message_id' => $emailMessage->id,
                        'attachment_index' => (int) $index,
                        'disk'             => 'imap',
                        'path'             => '',
                        'original_name'    => $originalName,
                        'mime_type'        => $mimeType,
                        'size'             => $size,
                    ]);
                }
            }
        }

        try {
            $folder->cached_total  = (int) $f->messages()->all()->count();
            $folder->cached_unread = (int) $f->messages()->unseen()->count();
        } catch (\Throwable $e) {
            $folder->cached_total  = EmailMessage::where('email_folder_id', $folder->id)->count();
            $folder->cached_unread = EmailMessage::where('email_folder_id', $folder->id)->where('seen', false)->count();
        }

        $folder->last_synced_at = now();
        $folder->save();
    }

    /**
     * Larger messages are imported from their headers only (no body / attachments). Decoding
     * makes several copies of a message: a ~9 MB sent mail still crashed the 128 MB run.
     */
    public const MAX_BODY_BYTES = 4 * 1024 * 1024;

    /**
     * The messages not imported yet, newest first (at most $limit), fetched ONE AT A TIME.
     * Yields uid => ['message' => Message, 'body' => bool].
     *
     * It used to download the whole folder (bodies + attachments) in one go and keep 200. One
     * sent e-mail with a huge attachment (mailbox #106 Sent, 14 Nov 2026) then crashed every
     * 5-minute run at the 128 MB limit — nothing after it synced for 16 days and the account
     * stayed busy (florida slow, 30 Nov 2026). Now: the UID list (numbers only), then each new
     * message's size, then each message on its own; over MAX_BODY_BYTES only its headers.
     */
    public function newMessages($client, $imapFolder, int $lastUid): \Generator
    {
        $uids = collect($imapFolder->messages()->all()->search())
            ->map(fn ($uid) => (int) $uid)
            ->filter(fn ($uid) => $uid > $lastUid)
            ->sortDesc()
            ->take($this->limit)
            ->values();

        if ($uids->isEmpty()) {
            return;
        }

        $sizes = $this->messageSizes($client, $uids->all());

        foreach ($uids as $uid) {
            $size     = $sizes[$uid] ?? null;
            $withBody = $size !== null && $size <= self::MAX_BODY_BYTES;
            if (! $withBody) {
                Log::info('[mailbox:sync] importing headers only', [
                    'account' => $this->emailAccountId, 'folder' => $this->folderKey, 'uid' => $uid, 'bytes' => $size,
                ]);
            }

            yield $uid => [
                'message' => $imapFolder->messages()->setFetchBody($withBody)->setFetchFlags(true)->getMessageByUid($uid),
                'body'    => $withBody,
            ];
        }
    }

    /** "128M" / "1G" / "134217728" → bytes. */
    private function bytes(string $value): int
    {
        $value = trim($value);
        $unit  = strtoupper(substr($value, -1));
        $num   = (int) $value;

        return match ($unit) {
            'G'     => $num * 1024 * 1024 * 1024,
            'M'     => $num * 1024 * 1024,
            'K'     => $num * 1024,
            default => $num,
        };
    }

    /** uid => size in bytes (RFC822.SIZE), asked of the server without downloading anything. */
    private function messageSizes($client, array $uids): array
    {
        try {
            $connection = $client->getConnection();
            if (! method_exists($connection, 'fetch')) {
                return [];
            }
            $sizes = $connection->fetch(['RFC822.SIZE'], $uids, null, \Webklex\PHPIMAP\IMAP::ST_UID)->validatedData();

            return collect((array) $sizes)->mapWithKeys(fn ($size, $uid) => [(int) $uid => (int) $size])->all();
        } catch (\Throwable $e) {
            // Unknown size → headers only, which can never run out of memory.
            Log::warning('[mailbox:sync] could not read message sizes: ' . $e->getMessage(), ['account' => $this->emailAccountId]);

            return [];
        }
    }

    private function imapClient(EmailAccount $acc)
    {
        $cm = new ClientManager();
        $client = $cm->make([
            'host'          => $acc->imap_host ?: config('mailbox.imap_host'),
            'port'          => (int) ($acc->imap_port ?: config('mailbox.imap_port')),
            'encryption'    => $acc->imap_encryption ?: config('mailbox.imap_encryption'),
            'validate_cert' => true,
            'username'      => $acc->username ?: $acc->email,
            'password'      => Crypt::decryptString($acc->password_enc),
            'protocol'      => 'imap',
        ]);
        $client->connect();
        return $client;
    }

    private function resolveFolderName($client, string $key, ?string $current): string
    {
        if ($current) { try { $client->getFolder($current); return $current; } catch (\Throwable $e) {} }
        $map = [
            'INBOX'  => ['INBOX'],
            'Sent'   => ['Sent', 'Sent Items', 'INBOX.Sent'],
            'Drafts' => ['Drafts', 'INBOX.Drafts'],
            'Junk'   => ['Junk', 'Spam', 'INBOX.Junk'],
            'Trash'  => ['Trash', 'Deleted Items', 'INBOX.Trash'],
        ];
        foreach (($map[$key] ?? [$key]) as $name) {
            try { $client->getFolder($name); return $name; } catch (\Throwable $e) {}
        }
        return $key;
    }

    private function extractAddressData($value): array
    {
        $email = null; $name = null;
        try {
            if (is_array($value) && count($value)) return $this->extractAddressData(array_values($value)[0]);
            if (is_object($value)) {
                $email = $value->mail ?? $value->email ?? null;
                $name  = $value->personal ?? $value->name ?? null;
                if ($email) return [$email, $name];
                if (method_exists($value, '__toString')) return $this->extractAddressData((string) $value);
            }
            if (is_string($value)) {
                $value = trim($value);
                if (preg_match('/^(.*)<([^>]+)>$/', $value, $m)) return [trim($m[2]), trim($m[1], "\"' ")];
                if (filter_var($value, FILTER_VALIDATE_EMAIL)) return [$value, null];
            }
        } catch (\Throwable $e) {}
        return [$email, $name];
    }

    private function extractSingleEmail($value): ?string
    {
        [$email] = $this->extractAddressData($value);
        return $email;
    }
}
