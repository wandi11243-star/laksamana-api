<?php

use App\Modules\Marketing\Services\MarketingJejak;

it('spells out what changed and skips what did not', function () {
    $changes = MarketingJejak::changes(
        ['nama' => 'Sinta', 'kemitraan' => '', 'paxBiasa' => 20, 'payments' => [], 'mktPIC' => 'u1', 'updatedAt' => 1],
        ['nama' => 'Sinta', 'kemitraan' => 'Sponsor', 'paxBiasa' => '20', 'payments' => [['rp' => 5]], 'mktPIC' => 'u2', 'updatedAt' => 2],
        fn (string $id) => ['u1' => 'Andi', 'u2' => 'Budi'][$id] ?? $id,
    );

    expect($changes)->toEqualCanonicalizing(['Kerja sama: — → Sponsor', 'Pembayaran diubah', 'Marketing PIC: Andi → Budi']);
});

it('cuts a long list of changes', function () {
    expect(MarketingJejak::line(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h']))->toBe('a · b · c · d · e · f · +2 lainnya');
});
