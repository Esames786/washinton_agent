<?php

namespace Tests\Feature;

use App\Jobs\SyncMailboxFolderJob;
use Mockery;
use Tests\TestCase;

/**
 * 30 Nov 2026, florida slow: mailbox:sync downloaded every message of a folder (bodies and
 * attachments) every 5 minutes, then kept 200 — on a big inbox it died at 128 MB each run and
 * imported nothing. Now only messages newer than the last imported UID are downloaded. The
 * IMAP folder is faked; nothing connects to a mail server.
 */
class MailboxSyncFetchTest extends TestCase
{
    /** A fake IMAP folder whose search() returns $uids and whose get() returns $fetched. */
    private function folder(array $uids, array $fetched = [])
    {
        $query = Mockery::mock();
        $query->shouldReceive('all')->andReturnSelf();
        $query->shouldReceive('search')->andReturn(collect($uids));
        foreach (['setFetchBody', 'setFetchFlags', 'setFetchOrderDesc', 'limit'] as $m) {
            $query->shouldReceive($m)->andReturnSelf();
        }
        $query->shouldReceive('get')->andReturn(collect(array_map(fn ($u) => new class($u) {
            public function __construct(private int $uid) {}
            public function getUid() { return $this->uid; }
        }, $fetched)));

        $folder = Mockery::mock();
        $folder->shouldReceive('messages')->andReturn($query);

        return [$folder, $query];
    }

    public function test_nothing_new_downloads_nothing(): void
    {
        [$folder, $query] = $this->folder([498, 499, 500]);

        $this->assertCount(0, (new SyncMailboxFolderJob(1, 'inbox'))->newMessages($folder, 500));
        $query->shouldNotHaveReceived('get');
    }

    public function test_only_the_new_messages_are_downloaded_newest_first(): void
    {
        [$folder, $query] = $this->folder([499, 500, 501, 502], [501, 502]);

        $msgs = (new SyncMailboxFolderJob(1, 'inbox'))->newMessages($folder, 500);

        $query->shouldHaveReceived('limit')->with(2)->once();
        $query->shouldHaveReceived('setFetchOrderDesc')->once();
        $query->shouldHaveReceived('setFetchBody')->with(true);
        $this->assertSame([502, 501], $msgs->map(fn ($m) => $m->getUid())->values()->all());
    }

    public function test_first_sync_takes_the_newest_200_not_the_whole_folder(): void
    {
        [$folder, $query] = $this->folder(range(1, 5000));

        (new SyncMailboxFolderJob(1, 'inbox'))->newMessages($folder, 0);

        $query->shouldNotHaveReceived('search');
        $query->shouldHaveReceived('limit')->with(200)->once();
    }

    public function test_a_burst_of_new_mail_is_capped_at_the_limit(): void
    {
        [$folder, $query] = $this->folder(range(1, 1000));

        (new SyncMailboxFolderJob(1, 'inbox', 50))->newMessages($folder, 100);

        $query->shouldHaveReceived('limit')->with(50)->once();
    }
}
