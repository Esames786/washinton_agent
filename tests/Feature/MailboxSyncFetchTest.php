<?php

namespace Tests\Feature;

use App\Jobs\SyncMailboxFolderJob;
use Mockery;
use Tests\TestCase;

/**
 * 30 Nov 2026, florida slow: mailbox:sync downloaded every message of a folder in one go; one
 * sent e-mail with a huge attachment (mailbox #106) crashed every 5-minute run at 128 MB for
 * 16 days. Now only new messages are fetched, one at a time, and over 10 MB only the headers.
 * The IMAP server is faked; nothing connects to a mail server.
 */
class MailboxSyncFetchTest extends TestCase
{
    private array $fetched = [];

    /** Fake client + folder: search() returns $uids, the size lookup returns $sizes (or throws). */
    private function imap(array $uids, $sizes): array
    {
        $this->fetched = [];

        $folder = Mockery::mock();
        $folder->shouldReceive('messages')->andReturnUsing(function () use ($uids) {
            $q = Mockery::mock();
            $q->shouldReceive('all')->andReturnSelf();
            $q->shouldReceive('search')->andReturn(collect($uids));
            $q->shouldReceive('setFetchFlags')->andReturnSelf();
            $withBody = null;
            $q->shouldReceive('setFetchBody')->andReturnUsing(function ($b) use (&$withBody, $q) { $withBody = $b; return $q; });
            $q->shouldReceive('getMessageByUid')->andReturnUsing(function ($uid) use (&$withBody) {
                $this->fetched[$uid] = $withBody;
                return (object) ['uid' => $uid];
            });
            return $q;
        });

        $response = Mockery::mock(\Webklex\PHPIMAP\Connection\Protocols\Response::class);
        $sizes instanceof \Throwable
            ? $response->shouldReceive('validatedData')->andThrow($sizes)
            : $response->shouldReceive('validatedData')->andReturn($sizes);
        $connection = Mockery::mock(\Webklex\PHPIMAP\Connection\Protocols\ImapProtocol::class);
        $connection->shouldReceive('fetch')->andReturn($response);
        $client = Mockery::mock();
        $client->shouldReceive('getConnection')->andReturn($connection);

        return [$client, $folder];
    }

    private function run_(array $uids, $sizes, int $lastUid, int $limit = 200): array
    {
        [$client, $folder] = $this->imap($uids, $sizes);
        $out = [];
        foreach ((new SyncMailboxFolderJob(1, 'sent', $limit))->newMessages($client, $folder, $lastUid) as $uid => $item) {
            $out[$uid] = $item['body'];
        }

        return $out;
    }

    public function test_nothing_new_downloads_nothing(): void
    {
        $this->assertSame([], $this->run_([498, 499, 500], [], 500));
        $this->assertSame([], $this->fetched);
    }

    public function test_only_new_messages_one_at_a_time_newest_first(): void
    {
        $out = $this->run_([499, 500, 501, 502], [501 => 20000, 502 => 35000], 500);

        $this->assertSame([502 => true, 501 => true], $out);
        $this->assertSame([502, 501], array_keys($this->fetched));
    }

    public function test_a_huge_message_is_imported_from_its_headers_only(): void
    {
        $out = $this->run_([13, 14, 15], [14 => 80 * 1024 * 1024, 15 => 4000], 13);

        $this->assertSame([15 => true, 14 => false], $out);
        $this->assertFalse($this->fetched[14]);   // the body of the 80 MB mail is never downloaded
    }

    public function test_a_9_mb_mail_is_headers_only_too(): void
    {
        // A ~9 MB sent mail still crashed the 128 MB run after the first fix (30 Nov 12:05).
        $out = $this->run_([20, 21], [20 => 9 * 1024 * 1024, 21 => 3 * 1024 * 1024], 19);

        $this->assertSame([21 => true, 20 => false], $out);
    }

    public function test_unknown_sizes_mean_headers_only(): void
    {
        $out = $this->run_([1, 2], new \RuntimeException('no size'), 0);

        $this->assertSame([2 => false, 1 => false], $out);
    }

    public function test_first_sync_and_bursts_are_capped_at_the_limit(): void
    {
        $out = $this->run_(range(1, 5000), array_fill_keys(range(1, 5000), 1000), 0, 50);

        $this->assertCount(50, $out);
        $this->assertSame(5000, array_key_first($out));
    }
}
