<?php

declare(strict_types=1);

use Grazulex\ShareLink\Facades\ShareLink as ShareLinkFacade;
use Grazulex\ShareLink\Models\ShareLink;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ZipReader;

function archiveTestFile(string $contents): string
{
    $dir = sys_get_temp_dir().'/sharelink-zip-'.bin2hex(random_bytes(4));
    @mkdir($dir);
    $path = $dir.'/'.bin2hex(random_bytes(4)).'.txt';
    file_put_contents($path, $contents);

    return $path;
}

it('streams several local files as a single zip archive', function (): void {
    $a = archiveTestFile('first file');
    $b = archiveTestFile(str_repeat('second file ', 200));

    $link = ShareLinkFacade::create([$a, $b])->generate();

    $response = $this->get('/share/'.$link->token);

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/zip');
    expect($response->headers->get('Content-Disposition'))->toContain('files.zip');

    $entries = ZipReader::entries($response->streamedContent());

    expect($entries)->toHaveCount(2)
        ->and($entries[basename($a)]['data'])->toBe('first file')
        ->and($entries[basename($b)]['data'])->toBe(str_repeat('second file ', 200));

    @unlink($a);
    @unlink($b);
});

it('uses custom entry and archive names and storage disks', function (): void {
    Storage::fake('docs');
    Storage::disk('docs')->put('contracts/2026/contract.pdf', 'PDF contract');
    $local = archiveTestFile('annex body');

    $link = ShareLinkFacade::create([
        'type' => 'files',
        'files' => [
            'docs:contracts/2026/contract.pdf',
            'annexes/annex-a.txt' => $local,
        ],
        'name' => 'contractor-pack',
    ])->generate();

    $response = $this->get('/share/'.$link->token)->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('contractor-pack.zip');

    $entries = ZipReader::entries($response->streamedContent());

    expect(array_keys($entries))->toBe(['contract.pdf', 'annexes/annex-a.txt'])
        ->and($entries['contract.pdf']['data'])->toBe('PDF contract')
        ->and($entries['annexes/annex-a.txt']['data'])->toBe('annex body');

    @unlink($local);
});

it('deduplicates entries sharing the same file name', function (): void {
    Storage::fake('a');
    Storage::fake('b');
    Storage::disk('a')->put('report.pdf', 'from a');
    Storage::disk('b')->put('report.pdf', 'from b');

    $link = ShareLinkFacade::create(['a:report.pdf', 'b:report.pdf'])->generate();

    $entries = ZipReader::entries($this->get('/share/'.$link->token)->streamedContent());

    expect($entries['report.pdf']['data'])->toBe('from a')
        ->and($entries['report (2).pdf']['data'])->toBe('from b');
});

it('skips missing files', function (): void {
    $present = archiveTestFile('still here');

    $link = ShareLinkFacade::create([$present, '/definitely/missing/file.pdf', 'nodisk:missing.pdf'])->generate();

    $entries = ZipReader::entries($this->get('/share/'.$link->token)->streamedContent());

    expect(array_keys($entries))->toBe([basename($present)]);

    @unlink($present);
});

it('falls back to the JSON resource when no file is available', function (): void {
    $link = ShareLinkFacade::create(['/definitely/missing/a.pdf', '/definitely/missing/b.pdf'])->generate();

    $this->get('/share/'.$link->token)
        ->assertOk()
        ->assertJsonPath('resource.type', 'files')
        ->assertJsonPath('downloads', 0);

    // Clients asking for JSON get the same resource, wrapped under "data"
    $this->getJson('/share/'.$link->token)
        ->assertOk()
        ->assertJsonPath('data.resource.type', 'files')
        ->assertJsonPath('data.downloads', 0);
});

it('counts one download per archive and enforces the download limit', function (): void {
    $a = archiveTestFile('a');
    $b = archiveTestFile('b');

    $link = ShareLinkFacade::create([$a, $b])->maxDownloads(1)->generate();

    // A header-only preview does not consume the download allowance
    $head = $this->call('HEAD', '/share/'.$link->token);
    $head->assertOk()->assertHeader('Content-Type', 'application/zip');
    expect($head->headers->get('Content-Disposition'))->toContain('files.zip');

    $this->get('/share/'.$link->token)->assertOk();

    $this->get('/share/'.$link->token)
        ->assertStatus(429)
        ->assertJsonPath('code', 'sharelink.download_limit_reached');

    expect($link->fresh()->download_count)->toBe(1);

    @unlink($a);
    @unlink($b);
});

it('requires the password before serving the archive', function (): void {
    $a = archiveTestFile('secret a');

    $link = ShareLinkFacade::create([$a])->withPassword('s3cret')->generate();

    $this->get('/share/'.$link->token)->assertStatus(401);

    $entries = ZipReader::entries($this->get('/share/'.$link->token.'?password=s3cret')->streamedContent());
    expect($entries[basename($a)]['data'])->toBe('secret a');

    @unlink($a);
});

it('serves the archive once with burn after reading', function (): void {
    $a = archiveTestFile('burn me');

    $link = ShareLinkFacade::create([$a])->burnAfterReading()->generate();

    $entries = ZipReader::entries($this->get('/share/'.$link->token)->streamedContent());
    expect($entries[basename($a)]['data'])->toBe('burn me');

    $this->get('/share/'.$link->token)->assertStatus(410);

    @unlink($a);
});

it('serves files resources stored directly on the model', function (): void {
    $a = archiveTestFile('direct');

    $link = ShareLink::create([
        'resource' => ['type' => 'files', 'files' => [$a], 'name' => 'direct'],
        'token' => 'zip-direct',
    ]);

    $response = $this->get('/share/'.$link->token)->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('direct.zip')
        ->and(ZipReader::entries($response->streamedContent())[basename($a)]['data'])->toBe('direct');

    @unlink($a);
});
