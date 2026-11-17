<?php

use App\Modules\Bd\Services\BdFiles;
use App\Modules\Bd\Services\BdState;

/*
 * Sub-task notes and attachments (Nov 2026) as pure functions — no DB, so
 * they run in the DB-free Unit suite (CI): the old Panel's saveAll must not
 * wipe what the new Office stored, and only allowed file types get a key.
 */

$simpan = ['s1' => ['note' => 'Pakai vendor lama', 'files' => [['key' => 'bdf_0123456789abcdef.png', 'name' => 'foto.png']]]];

it('keeps a stored note and attachments when the old Panel sends the sub-task without them', function () use ($simpan) {
    $lama = ['id' => 't1', 'subtasks' => [['id' => 's1', 't' => 'Survey', 'done' => true], ['id' => 's2', 't' => 'Baru', 'done' => false]]];
    $r = BdState::pertahankanTambahanSub($lama, $simpan);

    expect($r['subtasks'][0]['note'])->toBe('Pakai vendor lama')
        ->and($r['subtasks'][0]['files'][0]['key'])->toBe('bdf_0123456789abcdef.png')
        ->and($r['subtasks'][0]['done'])->toBeTrue()
        ->and($r['subtasks'][1])->not->toHaveKey('note');
});

it('lets a client that sends the fields win, even when it empties them', function () use ($simpan) {
    $baru = ['id' => 't1', 'subtasks' => [['id' => 's1', 't' => 'Survey', 'done' => false, 'note' => '', 'files' => []]]];
    $r = BdState::pertahankanTambahanSub($baru, $simpan);

    expect($r['subtasks'][0]['note'])->toBe('')
        ->and($r['subtasks'][0]['files'])->toBe([]);
});

it('leaves a task without sub-tasks untouched', function () use ($simpan) {
    expect(BdState::pertahankanTambahanSub(['id' => 't1', 'name' => 'x'], $simpan))->toBe(['id' => 't1', 'name' => 'x']);
});

it('accepts images, PDF and office files only, and only its own key shape', function () {
    expect(BdFiles::ext('image/jpeg', 'a.jpg'))->toBe('jpg')
        ->and(BdFiles::ext('image/jpg', ''))->toBe('jpg')
        ->and(BdFiles::ext('', 'laporan.PDF'))->toBe('pdf')
        ->and(BdFiles::ext('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'x'))->toBe('xlsx')
        ->and(BdFiles::ext('application/x-msdownload', 'virus.exe'))->toBeNull()
        ->and(BdFiles::ext('text/html', 'a.html'))->toBeNull()
        ->and(BdFiles::validKey('bdf_0123456789abcdef.png'))->toBeTrue()
        ->and(BdFiles::validKey('../etc/passwd'))->toBeFalse()
        ->and(BdFiles::validKey('rc_0123456789abcdef.png'))->toBeFalse();
});
