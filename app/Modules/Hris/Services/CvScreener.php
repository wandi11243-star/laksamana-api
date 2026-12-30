<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

/**
 * The AI provider that reads a CV (R3), behind an interface so it can be
 * swapped. It only answers per criterion with a quote from the CV; the score
 * and the group are computed by HrisCvAnalisa, and HR decides.
 */
interface CvScreener
{
    /** Throws HrisError ai_belum_dikonfigurasi unless a key and a usable model are set. */
    public function pastikanSiap(): void;

    /**
     * @param  string  $teks  CV text with identity already removed (RedaksiPii::untukAi)
     * @param  array<int,array{posisi:string,tugas:string,kriteria:array<int,string>}>  $lowongan  the vacancies to compare with; tugas is its list of duties, may be empty
     * @return array{jawaban:array<string,mixed>,model:string,token_masuk:int,token_keluar:int} the provider's raw JSON answer, not yet trusted
     */
    public function nilai(string $teks, array $lowongan): array;
}
