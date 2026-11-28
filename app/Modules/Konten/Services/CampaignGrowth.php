<?php

namespace App\Modules\Konten\Services;

use RuntimeException;

/**
 * Pertumbuhan Akun + Iklan Meta (port of lib_campaign.php cg_harian_simpan,
 * cg_ig_harian, cg_tumbuh, cg_ads_sync, cg_ads_baca, cg_ads_ai) plus the
 * Instagram follower demographics (new). Tables cg_harian, cg_iklan and
 * cg_iklan_harian already exist live (created by the legacy backend); a read
 * on a missing table degrades to empty instead of running DDL.
 */
trait CampaignGrowth
{
    private const HARIAN_KOLOM = ['follower', 'follower_baru', 'views', 'reach', 'likes', 'comments', 'shares', 'saves', 'interaksi', 'likes_total', 'jml_post'];

    /** One day row per platform; null fields keep the stored value (COALESCE). */
    private function harianSimpan(string $platform, string $tgl, array $isi, string $sumber): void
    {
        $kol = self::HARIAN_KOLOM;
        $nilai = [$platform, $tgl];
        foreach ($kol as $k) {
            $nilai[] = isset($isi[$k]) ? (int) $isi[$k] : null;
        }
        $nilai[] = $sumber;
        $nilai[] = self::nowMs();
        $set = array_map(fn ($k) => "`$k` = COALESCE(VALUES(`$k`), `$k`)", $kol);
        $this->db()->update('INSERT INTO cg_harian (platform, tgl, `'.implode('`, `', $kol).'`, sumber, sync_at) VALUES ('
            .implode(', ', array_fill(0, count($kol) + 4, '?')).') ON DUPLICATE KEY UPDATE '.implode(', ', $set)
            .', sumber=VALUES(sumber), sync_at=VALUES(sync_at)', $nilai);
    }

    /** TikTok: a snapshot of follower & total likes per sync (no daily insights in the API). */
    private function tiktokPotret(array $user): void
    {
        try {
            $this->harianSimpan('tiktok', self::wibDate(0), ['follower' => (int) ($user['follower_count'] ?? 0),
                'likes_total' => (int) ($user['likes_count'] ?? 0), 'jml_post' => (int) ($user['video_count'] ?? 0)], 'potret');
        } catch (\Throwable) {
            // growth data never fails the post sync
        }
    }

    /**
     * Instagram account insights per day, done in instalments (3 latest days
     * always, then missing days back to 90, 15 per sync) + follower_baru for
     * the last 30 days + follower demographics. Errors never fail the sync.
     */
    private function igHarian(string $tok, int $follower): void
    {
        try {
            $this->harianSimpan('instagram', self::wibDate(0), ['follower' => $follower], 'api');
            $ada = [];
            foreach ($this->db()->select("SELECT tgl FROM cg_harian WHERE platform='instagram' AND reach IS NOT NULL") as $r) {
                $ada[(string) $r->tgl] = true;
            }
            $daftar = [];
            for ($i = 1; $i <= 90 && count($daftar) < 15; $i++) {
                $t = self::wibDate(-$i);
                if ($i <= 3 || ! isset($ada[$t])) {
                    $daftar[] = $t;
                }
            }
            $metrikSet = ['views,reach,likes,comments,shares,saves,total_interactions', 'reach,likes,comments,shares,saves,total_interactions', 'reach'];
            $pakai = 0;
            foreach ($daftar as $t) {
                if ($this->overBudget()) {
                    break;
                }
                $mulai = strtotime($t.' 00:00:00 UTC') - 7 * 3600;
                $hasil = null;
                for ($m = $pakai; $m < count($metrikSet); $m++) {
                    $r = $this->http('GET', self::IG_GRAPH.'/me/insights?'.http_build_query(['metric' => $metrikSet[$m], 'period' => 'day',
                        'metric_type' => 'total_value', 'since' => $mulai, 'until' => $mulai + 86400, 'access_token' => $tok]), [], null, 20);
                    if (is_array($r['data']['data'] ?? null)) {
                        $hasil = $r['data']['data'];
                        $pakai = $m;
                        break;
                    }
                }
                if ($hasil === null) {
                    continue;
                }
                $o = [];
                foreach ($hasil as $x) {
                    $v = $x['total_value']['value'] ?? ($x['values'][0]['value'] ?? null);
                    if (isset($x['name']) && is_numeric($v)) {
                        $o[(string) $x['name']] = (int) $v;
                    }
                }
                $this->harianSimpan('instagram', $t, ['views' => $o['views'] ?? null, 'reach' => $o['reach'] ?? null,
                    'likes' => $o['likes'] ?? null, 'comments' => $o['comments'] ?? null, 'shares' => $o['shares'] ?? null,
                    'saves' => $o['saves'] ?? null, 'interaksi' => $o['total_interactions'] ?? null], 'api');
            }
            $r = $this->http('GET', self::IG_GRAPH.'/me/insights?'.http_build_query(['metric' => 'follower_count', 'period' => 'day',
                'since' => strtotime(self::wibDate(-29).' 00:00:00 UTC') - 7 * 3600,
                'until' => strtotime(self::wibDate(0).' 00:00:00 UTC') - 7 * 3600, 'access_token' => $tok]), [], null, 20);
            foreach ((is_array($r['data']['data'][0]['values'] ?? null) ? $r['data']['data'][0]['values'] : []) as $v) {
                if (! isset($v['end_time'], $v['value']) || ! is_numeric($v['value'])) {
                    continue;
                }
                // end_time = end of the day; the day meant is the one before (WIB)
                $t = gmdate('Y-m-d', strtotime((string) $v['end_time']) + 7 * 3600 - 86400);
                $this->harianSimpan('instagram', $t, ['follower_baru' => (int) $v['value']], 'api');
            }
        } catch (\Throwable) {
        }
        try {
            $this->igDemografiTarik($tok);
        } catch (\Throwable) {
        }
    }

    /**
     * follower_demographics (lifetime) by age, gender, city and country,
     * cached in cg_setting `ig_demografi`. Instagram only answers for accounts
     * with at least 100 followers.
     */
    private function igDemografiTarik(string $tok): void
    {
        $out = ['at' => self::nowMs()];
        foreach (['age' => 'umur', 'gender' => 'gender', 'city' => 'kota', 'country' => 'negara'] as $b => $k) {
            $r = $this->http('GET', self::IG_GRAPH.'/me/insights?'.http_build_query(['metric' => 'follower_demographics',
                'period' => 'lifetime', 'metric_type' => 'total_value', 'breakdown' => $b, 'access_token' => $tok]), [], null, 20);
            $baris = [];
            foreach (($r['data']['data'][0]['total_value']['breakdowns'][0]['results'] ?? []) as $x) {
                $label = (string) ($x['dimension_values'][0] ?? '');
                if ($label !== '' && is_numeric($x['value'] ?? null)) {
                    $baris[] = ['label' => $label, 'n' => (int) $x['value']];
                }
            }
            usort($baris, fn ($a, $b) => $b['n'] <=> $a['n']);
            $out[$k] = $k === 'kota' || $k === 'negara' ? array_slice($baris, 0, 10) : $baris;
            if ($baris === [] && isset($r['data']['error']['message'])) {
                $out['galat'] = self::cut((string) $r['data']['error']['message'], 300);
            }
        }
        $this->saveSetting('ig_demografi', (string) json_encode($out, JSON_UNESCAPED_UNICODE));
    }

    public function demografi(): array
    {
        $d = json_decode($this->setting('ig_demografi'), true);

        return is_array($d) ? $d + ['umur' => [], 'gender' => [], 'kota' => [], 'negara' => []]
            : ['at' => 0, 'umur' => [], 'gender' => [], 'kota' => [], 'negara' => []];
    }

    /** Growth page: daily rows for the range AND the previous one (for ▲/▼). */
    public function tumbuh(int $hari): array
    {
        $hari = max(7, min(365, $hari));
        $dari = self::wibDate(-$hari * 2);
        $harian = $iklan = [];
        $iklanAda = false;
        try {
            $harian = array_map(fn ($r) => (array) $r, $this->db()->select('SELECT * FROM cg_harian WHERE tgl >= ? ORDER BY tgl ASC', [$dari]));
        } catch (\Throwable) {
        }
        try {
            $iklan = array_map(fn ($r) => (array) $r, $this->db()->select('SELECT tgl, SUM(spend) spend, SUM(impresi) impresi, SUM(reach) reach,
                SUM(klik) klik, SUM(video_view) video_view, SUM(interaksi) interaksi, SUM(chat) chat
                FROM cg_iklan_harian WHERE tgl >= ? GROUP BY tgl ORDER BY tgl ASC', [$dari]));
            $iklanAda = (int) ($this->db()->selectOne('SELECT COUNT(*) c FROM cg_iklan_harian')->c ?? 0) > 0;
        } catch (\Throwable) {
        }
        $akun = [];
        foreach ($this->db()->select('SELECT platform, nama, follower, sync_at FROM cg_akun') as $a) {
            $akun[(string) $a->platform] = ['nama' => (string) $a->nama, 'follower' => (int) $a->follower, 'syncAt' => (int) $a->sync_at];
        }

        return ['hari' => $hari, 'kini' => self::wibDate(0), 'harian' => $harian, 'iklan' => $iklan,
            'iklanAda' => $iklanAda, 'akun' => $akun, 'demografi' => $this->demografi()];
    }

    // ─────────────────────────── Iklan (Meta Ads) ──

    /** The result that counts for an ad, chosen by its campaign objective. */
    public static function adsHasil(string $objective, mixed $actions, mixed $reach): array
    {
        $a = [];
        foreach (is_array($actions) ? $actions : [] as $x) {
            if (isset($x['action_type'], $x['value'])) {
                $a[(string) $x['action_type']] = (float) $x['value'];
            }
        }
        $o = strtoupper($objective);
        $coba = function (array $daftar) use ($a) {
            foreach ($daftar as $k => $label) {
                if (($a[$k] ?? 0) > 0) {
                    return [$label, $a[$k]];
                }
            }

            return null;
        };
        $chat = ['onsite_conversion.messaging_conversation_started_7d' => 'Chat dimulai', 'onsite_conversion.total_messaging_connection' => 'Chat dimulai'];
        $klik = ['link_click' => 'Klik tautan', 'landing_page_view' => 'Klik tautan'];
        $lead = ['lead' => 'Prospek (lead)', 'onsite_conversion.lead_grouped' => 'Prospek (lead)', 'offsite_conversion.fb_pixel_lead' => 'Prospek (lead)'];
        $beli = ['purchase' => 'Pembelian', 'offsite_conversion.fb_pixel_purchase' => 'Pembelian', 'omni_purchase' => 'Pembelian'];
        $video = ['video_view' => 'Video views'];
        $intr = ['post_engagement' => 'Interaksi', 'page_engagement' => 'Interaksi'];
        if (str_contains($o, 'AWARENESS') || $o === 'REACH') {
            return ['Jangkauan', (float) $reach];
        }
        $urut = [];
        if ($o === 'VIDEO_VIEWS') {
            $urut[] = $video;
        }
        if (str_contains($o, 'LEAD')) {
            $urut[] = $lead;
        }
        if (str_contains($o, 'SALES') || $o === 'CONVERSIONS') {
            $urut[] = $beli;
        }
        if (str_contains($o, 'TRAFFIC') || $o === 'LINK_CLICKS') {
            $urut[] = $klik;
        }
        if (str_contains($o, 'ENGAGEMENT') || $o === 'MESSAGES') {
            $urut[] = $chat;
            $urut[] = $intr;
        }
        $urut[] = $chat + $lead + $beli + $klik + $video + $intr;
        foreach ($urut as $d) {
            if ($r = $coba($d)) {
                return $r;
            }
        }

        return ['', 0];
    }

    /** Pull per-ad insights (7/30/max) + account spend per day (90 days). */
    public function adsSync(): array
    {
        $tok = $this->adsToken();
        $akunList = $this->adsAccounts();
        if ($tok === '' || ! $akunList) {
            throw new RuntimeException('Token iklan & ID akun iklan belum diisi di Pengaturan.');
        }
        @set_time_limit(170);
        $now = self::nowMs();
        $tokQ = ['access_token' => $tok];
        try {
            $jumlah = 0;
            foreach ($akunList as $akun) {
                $meta = [];
                foreach ($this->adsAll('/act_'.$akun.'/ads?'.http_build_query(['fields' => 'id,effective_status,campaign{objective},creative{thumbnail_url,image_url,instagram_permalink_url,effective_instagram_media_id}', 'limit' => 200] + $tokQ)) as $ad) {
                    $meta[(string) $ad['id']] = $ad;
                }
                foreach (['7' => 'last_7d', '30' => 'last_30d', 'max' => 'maximum'] as $pe => $preset) {
                    $rows = $this->adsAll('/act_'.$akun.'/insights?'.http_build_query(['level' => 'ad', 'date_preset' => $preset,
                        'fields' => 'ad_id,ad_name,adset_name,campaign_name,objective,spend,impressions,reach,clicks,inline_link_clicks,ctr,cpm,frequency,actions,video_play_actions,date_start,date_stop',
                        'limit' => 200] + $tokQ));
                    foreach ($rows as $x) {
                        $id = (string) ($x['ad_id'] ?? '');
                        if ($id === '') {
                            continue;
                        }
                        $m = $meta[$id] ?? [];
                        $cr = $m['creative'] ?? [];
                        $obj = (string) ($x['objective'] ?? ($m['campaign']['objective'] ?? ''));
                        $acts = $x['actions'] ?? [];
                        $hs = self::adsHasil($obj, $acts, $x['reach'] ?? 0);
                        $vv = (int) ($x['video_play_actions'][0]['value'] ?? 0);
                        foreach ($acts as $ac) {
                            if (($ac['action_type'] ?? '') === 'video_view') {
                                $vv = max($vv, (int) $ac['value']);
                            }
                        }
                        $this->db()->update('INSERT INTO cg_iklan (ad_id, periode, akun, nama, kampanye, adset, objective, status, thumb, permalink, ig_media,
                              spend, impresi, reach, klik, ctr, cpm, frekuensi, video_view, hasil_label, hasil_n, tgl_mulai, tgl_selesai, actions, sync_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                            ON DUPLICATE KEY UPDATE akun=VALUES(akun), nama=VALUES(nama), kampanye=VALUES(kampanye), adset=VALUES(adset), objective=VALUES(objective),
                              status=VALUES(status), thumb=VALUES(thumb), permalink=VALUES(permalink), ig_media=VALUES(ig_media), spend=VALUES(spend),
                              impresi=VALUES(impresi), reach=VALUES(reach), klik=VALUES(klik), ctr=VALUES(ctr), cpm=VALUES(cpm), frekuensi=VALUES(frekuensi),
                              video_view=VALUES(video_view), hasil_label=VALUES(hasil_label), hasil_n=VALUES(hasil_n), tgl_mulai=VALUES(tgl_mulai),
                              tgl_selesai=VALUES(tgl_selesai), actions=VALUES(actions), sync_at=VALUES(sync_at)', [
                            $id, $pe, $akun, self::cut((string) ($x['ad_name'] ?? ''), 255), self::cut((string) ($x['campaign_name'] ?? ''), 255),
                            self::cut((string) ($x['adset_name'] ?? ''), 255), self::cut($obj, 60), self::cut((string) ($m['effective_status'] ?? ''), 40),
                            self::cut((string) ($cr['thumbnail_url'] ?? ($cr['image_url'] ?? '')), 900), self::cut((string) ($cr['instagram_permalink_url'] ?? ''), 600),
                            self::cut((string) ($cr['effective_instagram_media_id'] ?? ''), 80),
                            (float) ($x['spend'] ?? 0), (int) ($x['impressions'] ?? 0), (int) ($x['reach'] ?? 0),
                            (int) ($x['inline_link_clicks'] ?? ($x['clicks'] ?? 0)), (float) ($x['ctr'] ?? 0), (float) ($x['cpm'] ?? 0),
                            (float) ($x['frequency'] ?? 0), $vv, self::cut((string) $hs[0], 60), (int) round($hs[1]),
                            self::validDate($x['date_start'] ?? ''), self::validDate($x['date_stop'] ?? ''),
                            json_encode($acts, JSON_UNESCAPED_UNICODE), $now]);
                        if ($pe === 'max') {
                            $jumlah++;
                        }
                    }
                }
                $hari = $this->adsAll('/act_'.$akun.'/insights?'.http_build_query(['level' => 'account', 'date_preset' => 'last_90d', 'time_increment' => 1,
                    'fields' => 'spend,impressions,reach,inline_link_clicks,actions,date_start', 'limit' => 100] + $tokQ));
                foreach ($hari as $x) {
                    $tg = self::validDate($x['date_start'] ?? '');
                    if ($tg === null) {
                        continue;
                    }
                    $ac = [];
                    foreach (($x['actions'] ?? []) as $a) {
                        if (isset($a['action_type'], $a['value'])) {
                            $ac[(string) $a['action_type']] = (int) $a['value'];
                        }
                    }
                    $this->db()->update('INSERT INTO cg_iklan_harian (tgl, akun, spend, impresi, reach, klik, video_view, interaksi, chat, sync_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE spend=VALUES(spend), impresi=VALUES(impresi), reach=VALUES(reach), klik=VALUES(klik),
                          video_view=VALUES(video_view), interaksi=VALUES(interaksi), chat=VALUES(chat), sync_at=VALUES(sync_at)', [
                        $tg, $akun, (float) ($x['spend'] ?? 0), (int) ($x['impressions'] ?? 0), (int) ($x['reach'] ?? 0),
                        (int) ($x['inline_link_clicks'] ?? 0), $ac['video_view'] ?? 0, $ac['post_engagement'] ?? 0,
                        $ac['onsite_conversion.messaging_conversation_started_7d'] ?? 0, $now]);
                }
            }
            $this->saveSetting('ads_sync_at', (string) $now);
            $this->saveSetting('ads_galat', '');

            return ['jumlah' => $jumlah, 'syncAt' => $now];
        } catch (\Throwable $e) {
            try {
                $this->saveSetting('ads_galat', self::cut($e->getMessage(), 400));
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /** Ads of one period, ONLY from that period's latest sync, with the organic IG post. */
    public function adsBaca(string $periode): array
    {
        $pe = in_array($periode, ['7', '30', 'max'], true) ? $periode : '30';
        try {
            $terakhir = (int) ($this->db()->selectOne('SELECT MAX(sync_at) m FROM cg_iklan WHERE periode = ?', [$pe])->m ?? 0);
            $baris = array_map(fn ($r) => (array) $r, $this->db()->select('SELECT ad_id, akun, nama, kampanye, adset, objective, status, thumb, permalink,
                ig_media, spend, impresi, reach, klik, ctr, cpm, frekuensi, video_view, hasil_label, hasil_n, tgl_mulai, tgl_selesai
                FROM cg_iklan WHERE periode = ? AND sync_at = ? ORDER BY spend DESC LIMIT 1000', [$pe, $terakhir]));
        } catch (\Throwable) {
            return ['periode' => $pe, 'baris' => [], 'syncAt' => 0, 'galat' => $this->setting('ads_galat')];
        }
        $kode = fn (string $u) => preg_match('~instagram\.com/(?:[^/]+/)?(?:p|reel|reels|tv)/([A-Za-z0-9_-]+)~', $u, $m) ? $m[1] : '';
        $pid = $pkd = [];
        foreach ($this->db()->select("SELECT post_id, url, judul, views, likes, comments, tayang_at FROM cg_post WHERE platform='instagram'") as $p) {
            $isi = ['judul' => self::cut((string) $p->judul, 300), 'url' => (string) $p->url, 'views' => (int) $p->views,
                'likes' => (int) $p->likes, 'comments' => (int) $p->comments,
                'tanggal' => (int) $p->tayang_at > 0 ? gmdate('Y-m-d', intdiv((int) $p->tayang_at, 1000) + 7 * 3600) : ''];
            $pid[(string) $p->post_id] = $isi;
            if (($k = $kode((string) $p->url)) !== '') {
                $pkd[$k] = $isi;
            }
        }
        foreach ($baris as &$r) {
            foreach (['spend', 'ctr', 'cpm', 'frekuensi'] as $f) {
                $r[$f] = (float) $r[$f];
            }
            foreach (['impresi', 'reach', 'klik', 'video_view', 'hasil_n'] as $f) {
                $r[$f] = (int) $r[$f];
            }
            $k = $kode((string) $r['permalink']);
            $r['post'] = ((string) $r['ig_media'] !== '' && isset($pid[(string) $r['ig_media']])) ? $pid[(string) $r['ig_media']] : ($pkd[$k] ?? null);
            $r['kode'] = $k;
        }
        unset($r);

        return ['periode' => $pe, 'baris' => $baris, 'syncAt' => $terakhir, 'galat' => $this->setting('ads_galat')];
    }

    /** AI verdict per ad: continue / fix / stop, only on the given data. */
    public function adsAi(string $periode): array
    {
        $data = $this->adsBaca($periode);
        if (! $data['baris']) {
            throw new RuntimeException('Belum ada data iklan pada periode ini. Tekan Sinkronkan dulu.');
        }
        $ringkas = $ada = [];
        foreach (array_slice($data['baris'], 0, 60) as $r) {
            $n = (int) $r['hasil_n'];
            $sp = (float) $r['spend'];
            $ringkas[] = ['ad_id' => $r['ad_id'], 'nama' => $r['nama'], 'kampanye' => $r['kampanye'], 'tujuan' => $r['objective'],
                'status' => $r['status'], 'biaya' => round($sp), 'impresi' => $r['impresi'], 'jangkauan' => $r['reach'],
                'ctr' => $r['ctr'], 'frekuensi' => $r['frekuensi'], 'hasil' => $r['hasil_label'], 'jumlah_hasil' => $n,
                'biaya_per_hasil' => $n > 0 ? round($r['hasil_label'] === 'Jangkauan' ? $sp / $n * 1000 : $sp / $n) : null,
                'mulai' => $r['tgl_mulai'], 'selesai' => $r['tgl_selesai']];
            $ada[(string) $r['ad_id']] = (string) $r['nama'];
        }
        $periodeTeks = $data['periode'] === 'max' ? 'sepanjang waktu' : $data['periode'].' hari terakhir';
        $system = 'Kamu media buyer iklan Meta (Facebook & Instagram) untuk bisnis F&B di Indonesia. Jawab dalam Bahasa Indonesia. '
            .'Nilai HANYA dari data yang diberikan; jangan mengarang angka. Bandingkan biaya per hasil hanya antar iklan dengan jenis hasil yang sama. '
            .'Iklan dengan biaya kecil (di bawah Rp50.000) belum cukup data — sebutkan, jangan dihakimi. Mata uang Rupiah. Balas HANYA satu objek JSON.';
        $prompt = 'Profil brand: '.$this->setting('profil', self::PROFIL_BAWAAN)."\nPeriode: $periodeTeks\nData iklan (biaya_per_hasil untuk Jangkauan = per 1.000 orang):\n"
            .json_encode($ringkas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ."\n\nBentuk JSON:\n"
            .'{"ringkasan":"2-3 kalimat kondisi iklan secara umum",'
            .'"lanjutkan":[{"ad_id":"","nama":"","alasan":"angka yang mendukung","saran":"mis. naikkan budget bertahap 20%"}],'
            .'"perbaiki":[{"ad_id":"","nama":"","alasan":"","saran":"apa yang diubah: materi, hook, target, tujuan"}],'
            .'"hentikan":[{"ad_id":"","nama":"","alasan":"","saran":""}],'
            .'"saranUmum":["..."]}'
            ."\nMaksimal 5 iklan per kelompok. ad_id WAJIB persis dari data.";
        $r = $this->aiAsk($system, $prompt, 3000);
        $h = $r['hasil'];
        $out = ['ringkasan' => self::cut((string) ($h['ringkasan'] ?? ''), 800), 'model' => $r['model']];
        foreach (['lanjutkan', 'perbaiki', 'hentikan'] as $k) {
            $out[$k] = [];
            foreach ((is_array($h[$k] ?? null) ? $h[$k] : []) as $x) {
                if (! is_array($x) || ! isset($ada[(string) ($x['ad_id'] ?? '')])) {
                    continue;
                }
                $out[$k][] = ['ad_id' => (string) $x['ad_id'], 'nama' => $ada[(string) $x['ad_id']],
                    'alasan' => self::cut((string) ($x['alasan'] ?? ''), 400), 'saran' => self::cut((string) ($x['saran'] ?? ''), 400)];
                if (count($out[$k]) >= 5) {
                    break;
                }
            }
        }
        $out['saranUmum'] = [];
        foreach ((is_array($h['saranUmum'] ?? null) ? $h['saranUmum'] : []) as $x) {
            if (is_string($x)) {
                $out['saranUmum'][] = self::cut($x, 300);
            }
        }

        return $out;
    }
}
