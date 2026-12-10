<?php

namespace App\Services;

use App\Enums\BahanStatus;
use App\Enums\JenisBahan;
use App\Models\Bahan;
use App\Models\Event;
use App\Models\SlideJob;
use App\Models\SlideTema;
use App\Notifications\Masa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\ImageManager;
use PhpOffice\PhpPresentation\DocumentLayout;
use PhpOffice\PhpPresentation\IOFactory;
use PhpOffice\PhpPresentation\PhpPresentation;
use PhpOffice\PhpPresentation\Shape\AutoShape;
use PhpOffice\PhpPresentation\Shape\Chart\Series;
use PhpOffice\PhpPresentation\Shape\Chart\Type\Bar;
use PhpOffice\PhpPresentation\Shape\Drawing\File as Gambar;
use PhpOffice\PhpPresentation\Shape\Media;
use PhpOffice\PhpPresentation\Shape\RichText;
use PhpOffice\PhpPresentation\Slide;
use PhpOffice\PhpPresentation\Slide\Background\Color as BgColor;
use PhpOffice\PhpPresentation\Style\Alignment;
use PhpOffice\PhpPresentation\Style\Color;
use PhpOffice\PhpPresentation\Style\Fill;
use Throwable;
use ZipArchive;

/**
 * Jana fail .pptx (16:9) daripada event: slide tajuk, ringkasan statistik (carta native),
 * slide setiap event + galeri, dan video (dibenam ≤ 50 MB, atau poster + pautan).
 */
class PenjanaSlide
{
    public const W = 960;

    public const H = 540;

    public const VIDEO_MAX = 50 * 1024 * 1024;

    private const AUTO_GAMBAR = 4;

    private const FONT = 'Arial';

    private const TEKS = 'FF1F2937';

    private const SENYAP = 'FF6B7280';

    private const KUNYIT = 'FFE3A72F';

    private const LATAR = 'FFF3F6F4';

    private const PUTIH = 'FFFFFFFF';

    private const GARIS = 'FFE3E8E5';

    private PhpPresentation $p;

    private string $utama;

    private string $aksen;

    private string $organisasi;

    /** @var array{0: string, 1: int, 2: int}|null */
    private ?array $logo = null;

    private int $nombor = 0;

    /** @var array<string, string> nama shape video => laluan poster */
    private array $poster = [];

    public function __construct(private BahanStorage $storage) {}

    /** @return array{path: string, slides: int} */
    public function jana(SlideJob $job, string $dir): array
    {
        $param = $job->parameter;
        $tema = SlideTema::untuk($job->cawangan_id);
        $this->utama = 'FF'.strtoupper(ltrim($tema->warna_utama ?? '#0D3B36', '#'));
        $this->aksen = 'FF'.strtoupper(ltrim($tema->warna_aksen ?? '#0F7B5A', '#'));
        $this->organisasi = $tema->organisasi ?? 'Cawangan Penguatkuasaan Farmasi Pahang';
        if ($tema->logo_key) {
            $this->logo = $this->muatGambar($tema->logo_key, "{$dir}/logo", 600, png: true);
        }

        $events = Event::query()->with(['jenisEvent', 'daerah', 'lokasi', 'pic', 'laporan'])
            ->where('cawangan_id', $job->cawangan_id)
            ->whereIn('id', $param['eventIds'] ?? [])->orderBy('mula')->get();
        $media = $this->media($events, $param['bahanIds'] ?? null);

        $this->p = new PhpPresentation;
        $this->p->getLayout()->setDocumentLayout(DocumentLayout::LAYOUT_SCREEN_16X9);
        $this->p->getDocumentProperties()->setTitle($job->tajuk)->setCreator($this->organisasi)->setCompany($this->organisasi);

        $tempoh = $this->tempoh($param, $events);
        // Foto kolaj slide tajuk: gambar pertama dari 3 event pertama yang ada gambar
        $foto = $media->map(fn (Collection $c) => $c->first(fn (Bahan $b) => $b->jenis !== JenisBahan::Video))->filter()
            ->take(3)->map(fn (Bahan $b) => $this->gambarBahan($b, $dir))->filter()->values()->all();
        $this->slideTajuk($this->p->getActiveSlide(), $job->tajuk, $tempoh, $foto, $dir);
        if ($events->count() > 1) {
            if ($param['statistik'] ?? true) {
                $this->slideStatistik($events, $media, $tempoh);
            }
            $this->slideSenarai($events);
        }
        foreach ($events as $e) {
            $this->slideEvent($e, $media->get($e->id, collect()), $dir, (bool) ($param['video'] ?? true));
        }
        $this->slidePenutup();

        $path = "{$dir}/slide.pptx";
        IOFactory::createWriter($this->p, 'PowerPoint2007')->save($path);
        $this->betulkanPosterVideo($path);

        return ['path' => $path, 'slides' => $this->p->getSlideCount()];
    }

    /**
     * Bahan diluluskan bagi event. bahanIds null = pilihan automatik (4 gambar/poster pertama setiap event).
     *
     * @param  Collection<int, Event>  $events
     * @param  list<string>|null  $bahanIds
     * @return Collection<string, Collection<int, Bahan>>
     */
    private function media(Collection $events, ?array $bahanIds): Collection
    {
        $q = Bahan::query()->whereIn('event_id', $events->pluck('id'))
            ->where('status', BahanStatus::Diluluskan->value)->where('media_status', 'siap')
            ->orderBy('tarikh')->orderBy('created_at');
        if ($bahanIds !== null) {
            $q->whereIn('id', $bahanIds)->whereIn('jenis', [JenisBahan::Gambar->value, JenisBahan::Poster->value, JenisBahan::Video->value]);

            return $q->get()->groupBy('event_id')->map(fn ($c) => collect($c->all()))->toBase();
        }

        return $q->whereIn('jenis', [JenisBahan::Gambar->value, JenisBahan::Poster->value])->get()
            ->groupBy('event_id')->map(fn ($c) => collect($c->take(self::AUTO_GAMBAR)->values()->all()))->toBase();
    }

    /**
     * @param  array<string, mixed>  $param
     * @param  Collection<int, Event>  $events
     */
    private function tempoh(array $param, Collection $events): string
    {
        if (($param['mod'] ?? '') === 'julat' && isset($param['dari'], $param['hingga'])) {
            return Masa::hari(Carbon::parse($param['dari'])).' – '.Masa::hari(Carbon::parse($param['hingga']));
        }
        if ($events->isEmpty()) {
            return '';
        }
        $a = Masa::tarikh($events->first()->mula);
        $b = Masa::tarikh($events->last()->tamat);

        return $a === $b ? $a : "{$a} – {$b}";
    }

    // ── Slide ────────────────────────────────────────────────────────────────

    /** @param list<array{0: string, 1: int, 2: int}> $foto */
    private function slideTajuk(Slide $s, string $tajuk, string $tempoh, array $foto, string $dir): void
    {
        $s->setBackground((new BgColor)->setColor(new Color($this->utama)));
        $lebarTeks = 840;
        if ($foto !== []) {
            // Kolaj foto di sebelah kanan (dipotong memenuhi ruang)
            $lebarTeks = 470;
            $x = 580;
            $w = self::W - $x;
            if (count($foto) === 1) {
                $this->gambarPenuh($s, $foto[0], $x, 0, $w, self::H, $dir);
            } elseif (count($foto) === 2) {
                $this->gambarPenuh($s, $foto[0], $x, 0, $w, 268, $dir);
                $this->gambarPenuh($s, $foto[1], $x, 272, $w, 268, $dir);
            } else {
                $sw = intdiv($w - 4, 2);
                $this->gambarPenuh($s, $foto[0], $x, 0, $w, 300, $dir);
                $this->gambarPenuh($s, $foto[1], $x, 304, $sw, 236, $dir);
                $this->gambarPenuh($s, $foto[2], $x + $sw + 4, 304, $w - $sw - 4, 236, $dir);
            }
            $this->kotak($s, $x - 8, 0, 8, self::H, self::KUNYIT);
        } else {
            // Hiasan geometri bila tiada foto
            $this->kotak($s, 640, -120, 480, 480, $this->aksen, AutoShape::TYPE_OVAL);
            $this->kotak($s, 780, 330, 260, 260, self::KUNYIT, AutoShape::TYPE_OVAL);
        }
        if ($this->logo) {
            $this->letakGambar($s, $this->logo, 50, 40, 200, 70, kiri: true);
        }
        $this->teks($s, [mb_strtoupper($this->organisasi)], 50, 150, $lebarTeks, 20, 11, self::KUNYIT, bold: true);
        $baris = $this->barisAnggaran($tajuk, $foto !== [] ? 22 : 40);
        $saiz = $baris > 3 ? 26 : 34;
        $this->teks($s, [$tajuk], 50, 175, $lebarTeks, 170, $saiz, self::PUTIH, bold: true);
        $this->kotak($s, 50, 360, 70, 5, self::KUNYIT);
        $this->teks($s, [$tempoh], 50, 378, $lebarTeks, 30, 16, 'FFE5E7EB');
        $this->teks($s, ['Dijana pada '.Masa::tarikh(now())], 50, 490, $lebarTeks, 20, 10, 'FFB6C2BE');
    }

    /**
     * @param  Collection<int, Event>  $events
     * @param  Collection<string, Collection<int, Bahan>>  $media
     */
    private function slideStatistik(Collection $events, Collection $media, string $tempoh): void
    {
        $s = $this->slideKandungan('Ringkasan', $tempoh);
        $peserta = (int) $events->sum(fn (Event $e) => $e->laporan->peserta_sebenar ?? 0);
        $kpi = [
            ['Event', $events->count()],
            ['Peserta dicapai', $peserta],
            ['Daerah', $events->pluck('daerah_id')->unique()->count()],
            ['Foto & video', $media->flatten()->count()],
        ];
        foreach ($kpi as $i => [$label, $nilai]) {
            $x = 40 + $i * 224;
            $this->kotak($s, $x, 112, 208, 92, self::PUTIH, AutoShape::TYPE_ROUNDED_RECTANGLE);
            $this->kotak($s, $x, 124, 5, 68, $i === 1 ? self::KUNYIT : $this->aksen);
            $this->teks($s, [number_format($nilai)], $x + 18, 122, 180, 44, 28, $this->utama, bold: true);
            $this->teks($s, [$label], $x + 18, 166, 180, 22, 11, self::SENYAP);
        }

        $ikutJenis = $events->groupBy(fn (Event $e) => $e->jenisEvent->nama ?? 'Lain-lain')->map->count()->sortDesc();
        $pesertaDaerah = $events->groupBy(fn (Event $e) => $e->daerah->nama ?? '-')
            ->map(fn (Collection $c) => (int) $c->sum(fn (Event $e) => $e->laporan->peserta_sebenar ?? 0))->sortDesc();
        $tajukDaerah = $pesertaDaerah->count() > 8 ? 'Peserta ikut daerah (8 teratas)' : 'Peserta ikut daerah';
        $pesertaDaerah = $pesertaDaerah->take(8);
        foreach ([[40, 'Event ikut jenis', $ikutJenis->all()], [490, $tajukDaerah, $pesertaDaerah->all()]] as [$x, $tajuk, $data]) {
            $this->kotak($s, $x, 220, 430, 280, self::PUTIH);
            $this->teks($s, [$tajuk], $x + 18, 232, 400, 22, 12, $this->utama, bold: true);
            $this->carta($s, $tajuk, $data, $x + 10, 258, 410, 236);
        }
    }

    /** @param Collection<int, Event> $events */
    private function slideSenarai(Collection $events): void
    {
        $sehalaman = 9;
        $halaman = $events->values()->chunk($sehalaman);
        foreach ($halaman as $h => $kumpulan) {
            $s = $this->slideKandungan('Senarai event', $halaman->count() > 1 ? 'Halaman '.($h + 1).' / '.$halaman->count() : "{$events->count()} event");
            $lajur = [['Tarikh', 140], ['Event', 420], ['Daerah', 170], ['Peserta', 150]];
            $t = $s->createTableShape(count($lajur));
            $t->setOffsetX(40)->setOffsetY(108)->setWidth(880);
            $baris = [array_column($lajur, 0)];
            foreach ($kumpulan as $e) {
                $baris[] = [
                    Masa::tarikh($e->mula),
                    mb_strimwidth($e->nama, 0, 60, '…'),
                    $e->daerah->nama ?? '-',
                    $e->laporan ? number_format($e->laporan->peserta_sebenar) : '—',
                ];
            }
            foreach ($baris as $r => $nilai) {
                $row = $t->createRow();
                $row->setHeight($r === 0 ? 34 : 40);
                $latar = $r === 0 ? $this->utama : ($r % 2 ? self::PUTIH : 'FFF9FBFA');
                $row->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color($latar))->setEndColor(new Color($latar));
                foreach ($nilai as $c => $v) {
                    $cell = $row->getCell($c);
                    $cell->setWidth($lajur[$c][1]);
                    $cell->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color($latar))->setEndColor(new Color($latar));
                    foreach (['getTop', 'getBottom', 'getLeft', 'getRight'] as $sisi) {
                        $cell->getBorders()->{$sisi}()->setLineWidth(0.75)->setColor(new Color(self::GARIS));
                    }
                    $para = $cell->getActiveParagraph();
                    $para->getAlignment()->setHorizontal($c === 3 ? Alignment::HORIZONTAL_RIGHT : Alignment::HORIZONTAL_LEFT)
                        ->setVertical(Alignment::VERTICAL_CENTER)->setMarginLeft(10)->setMarginRight(10);
                    $para->createTextRun($v)->getFont()->setName(self::FONT)->setSize($r === 0 ? 11 : 12)
                        ->setBold($r === 0 || $c === 1)->setColor(new Color($r === 0 ? self::PUTIH : self::TEKS));
                }
            }
        }
    }

    /** @param Collection<int, Bahan> $bahan */
    private function slideEvent(Event $e, Collection $bahan, string $dir, bool $benamVideo): void
    {
        $s = $this->p->createSlide();
        $this->nombor++;
        $s->setBackground((new BgColor)->setColor(new Color(self::LATAR)));

        $gambar = $bahan->filter(fn (Bahan $b) => $b->jenis !== JenisBahan::Video)->values();
        $video = $bahan->filter(fn (Bahan $b) => $b->jenis === JenisBahan::Video)->values();
        $fail = $gambar->map(fn (Bahan $b) => $this->gambarBahan($b, $dir))->filter()->values();

        // Panel kanan: foto (dipotong memenuhi ruang) atau panel warna dengan bilangan peserta
        $px = 520;
        $pw = self::W - $px;
        $f = $fail->take(4)->values();
        if ($f->isEmpty()) {
            $this->kotak($s, $px, 0, $pw, self::H, $this->utama);
            $this->kotak($s, $px + 260, 330, 300, 300, $this->aksen, AutoShape::TYPE_OVAL);
            $this->teks($s, [$e->laporan ? number_format($e->laporan->peserta_sebenar) : '—'], $px + 40, 170, $pw - 80, 90, 60, self::PUTIH, bold: true);
            $this->teks($s, [$e->laporan ? 'peserta dicapai' : 'laporan belum dihantar'], $px + 44, 262, $pw - 80, 30, 16, 'FFD1D5DB');
        } elseif ($f->count() === 1) {
            $this->gambarPenuh($s, $f[0], $px, 0, $pw, self::H, $dir);
        } elseif ($f->count() === 2) {
            $this->gambarPenuh($s, $f[0], $px, 0, $pw, 268, $dir);
            $this->gambarPenuh($s, $f[1], $px, 272, $pw, 268, $dir);
        } else {
            $this->gambarPenuh($s, $f[0], $px, 0, $pw, 352, $dir);
            $n = $f->count() - 1;
            $tw = intdiv($pw - ($n - 1) * 4, $n);
            foreach ($f->slice(1)->values() as $i => $g) {
                $this->gambarPenuh($s, $g, $px + $i * ($tw + 4), 356, $i === $n - 1 ? $pw - $i * ($tw + 4) : $tw, 184, $dir);
            }
        }

        // Panel kiri: label jenis, tajuk, butiran, statistik
        $jenis = mb_strtoupper($e->jenisEvent->nama ?? 'Event');
        $this->kotak($s, 40, 40, 30 + (int) (mb_strlen($jenis) * 8.2), 24, self::KUNYIT, AutoShape::TYPE_ROUNDED_RECTANGLE);
        $this->teks($s, [$jenis], 40, 44, 30 + (int) (mb_strlen($jenis) * 8.2), 18, 10, $this->utama, bold: true, align: Alignment::HORIZONTAL_CENTER);
        $tajuk = mb_strimwidth($e->nama, 0, 110, '…');
        $bt = min(3, $this->barisAnggaran($tajuk, 30));
        $this->teks($s, [$tajuk], 40, 74, 450, 34 * $bt + 8, 24, $this->utama, bold: true);
        $y = 74 + 34 * $bt + 18;

        $tempat = trim(($e->lokasi->nama ?? $e->tempat ?? '-').($e->daerah ? ", {$e->daerah->nama}" : ''));
        foreach ([['TARIKH', Masa::julat($e->mula, $e->tamat)], ['LOKASI', $tempat], ['PEGAWAI BERTANGGUNGJAWAB', $e->pic->name ?? '-']] as [$label, $nilai]) {
            $nilai = mb_strimwidth($nilai, 0, 96, '…');
            $b = min(2, $this->barisAnggaran($nilai, 50));
            $this->kotak($s, 40, $y + 4, 8, 8, $this->aksen, AutoShape::TYPE_OVAL);
            $this->teks($s, [$label], 56, $y, 430, 16, 9, self::SENYAP, bold: true);
            $this->teks($s, [$nilai], 56, $y + 14, 430, 20 * $b + 4, 13, self::TEKS);
            $y += 40 + ($b - 1) * 18;
        }

        if ($f->isNotEmpty()) {
            $this->kotak($s, 40, $y + 4, 210, 64, self::PUTIH, AutoShape::TYPE_ROUNDED_RECTANGLE);
            $this->kotak($s, 40, $y + 14, 5, 44, self::KUNYIT);
            $this->teks($s, [$e->laporan ? number_format($e->laporan->peserta_sebenar) : '—'], 56, $y + 8, 190, 34, 24, $this->aksen, bold: true);
            $this->teks($s, [$e->laporan ? 'peserta dicapai' : 'laporan belum dihantar'], 56, $y + 42, 190, 18, 10, self::SENYAP);
            $y += 82;
        }
        if ($e->laporan?->ringkasan && $y < 450) {
            // Muat dalam ruang berbaki (~16pt sebaris, ~70 aksara sebaris pada 11pt), potong pada sempadan perkataan
            $baris = intdiv(500 - $y, 16);
            $this->teks($s, [$this->potong($e->laporan->ringkasan, $baris * 68)], 40, $y + 2, 450, 500 - $y, 11, 'FF4B5563');
        }
        $this->kaki($s, gelap: false, lebar: 460);

        foreach ($fail->slice(4)->values()->chunk(6) as $i => $chunk) {
            $g = $this->slideKandungan($e->nama, 'Galeri'.($fail->count() > 10 ? ' '.($i + 1) : ''));
            $this->gridPenuh($g, $chunk->values()->all(), 40, 104, 880, 392, $dir);
        }
        foreach ($video as $v) {
            $this->slideVideo($e, $v, $dir, $benamVideo);
        }
    }

    private function slideVideo(Event $e, Bahan $v, string $dir, bool $benam): void
    {
        $s = $this->p->createSlide();
        $this->nombor++;
        $s->setBackground((new BgColor)->setColor(new Color($this->utama)));
        $this->teks($s, ['VIDEO'], 40, 32, 300, 18, 10, self::KUNYIT, bold: true);
        $this->teks($s, [mb_strimwidth("{$e->nama} — {$v->tajuk}", 0, 90, '…')], 40, 50, 880, 34, 20, self::PUTIH, bold: true);
        $poster = $v->thumbnail_key ? $this->muatGambar($v->thumbnail_key, "{$dir}/poster-{$v->id}", 1280) : null;
        $boleh = $benam && $v->saiz <= self::VIDEO_MAX && $v->mime === 'video/mp4';

        [$x, $y, $w, $h] = [176, 100, 608, 342];
        if ($boleh) {
            $path = "{$dir}/video-{$v->id}.mp4";
            $this->storage->download($v->storage_key, $path);
            $m = (new Media)->setPath($path);
            $m->setName("video-{$v->id}")->setOffsetX($x)->setOffsetY($y);
            $m->setResizeProportional(false)->setWidth($w)->setHeight($h);
            $s->addShape($m);
            if ($poster) {
                $this->poster["video-{$v->id}"] = $poster;
            }
            $nota = 'Klik video untuk main (PowerPoint). Google Slides: buka pautan di bawah.';
        } else {
            $this->kotak($s, $x, $y, $w, $h, 'FF0A2E2A');
            if ($poster) {
                $this->letakGambar($s, $poster, $x, $y, $w, $h);
            }
            $nota = ($v->saiz > self::VIDEO_MAX ? 'Video melebihi 50 MB' : 'Video tidak dibenam').' — tonton di platform:';
        }
        $this->teks($s, [$nota], 40, 452, 880, 18, 10, 'FFD1D5DB', align: Alignment::HORIZONTAL_CENTER);
        $url = rtrim((string) config('app.frontend_url'), '/')."/bahan/{$v->id}";
        $link = $this->teks($s, [$url], 40, 470, 880, 20, 11, self::KUNYIT, bold: true, align: Alignment::HORIZONTAL_CENTER);
        $link->getHyperlink()->setUrl($url)->setTooltip('Buka video di platform');
        $this->kaki($s, gelap: true);
    }

    private function slidePenutup(): void
    {
        $s = $this->p->createSlide();
        $this->nombor++;
        $s->setBackground((new BgColor)->setColor(new Color($this->utama)));
        $this->kotak($s, 640, -120, 480, 480, $this->aksen, AutoShape::TYPE_OVAL);
        $this->kotak($s, 780, 330, 260, 260, self::KUNYIT, AutoShape::TYPE_OVAL);
        if ($this->logo) {
            $this->letakGambar($s, $this->logo, 50, 40, 200, 70, kiri: true);
        }
        $this->teks($s, ['Terima kasih'], 50, 200, 560, 70, 44, self::PUTIH, bold: true);
        $this->kotak($s, 50, 285, 70, 5, self::KUNYIT);
        $this->teks($s, [$this->organisasi], 50, 305, 560, 30, 16, 'FFE5E7EB');
    }

    /** Slide kandungan: latar lembut, tajuk dengan aksen kunyit, kaki slide. */
    private function slideKandungan(string $tajuk, string $sub = ''): Slide
    {
        $s = $this->p->createSlide();
        $this->nombor++;
        $s->setBackground((new BgColor)->setColor(new Color(self::LATAR)));
        $this->kotak($s, 40, 36, 44, 5, self::KUNYIT);
        $this->teks($s, [mb_strimwidth($tajuk, 0, 70, '…')], 40, 46, 700, 40, 24, $this->utama, bold: true);
        if ($sub !== '') {
            $this->teks($s, [$sub], 600, 56, 320, 22, 11, self::SENYAP, align: Alignment::HORIZONTAL_RIGHT);
        }
        $this->kaki($s, gelap: false);

        return $s;
    }

    private function kaki(Slide $s, bool $gelap, int $lebar = 880): void
    {
        $warna = $gelap ? 'FF9FB3AD' : self::SENYAP;
        $this->teks($s, [$this->organisasi], 40, 512, $lebar - 60, 16, 8, $warna);
        $this->teks($s, [(string) ($this->nombor + 1)], 40 + $lebar - 60, 512, 60, 16, 8, $warna, align: Alignment::HORIZONTAL_RIGHT);
    }

    // ── Primitif ─────────────────────────────────────────────────────────────

    /** Potong teks pada sempadan perkataan, tambah elipsis jika dipendekkan. */
    private function potong(string $teks, int $maks): string
    {
        $teks = trim((string) preg_replace('/\s+/', ' ', $teks));
        if (mb_strlen($teks) <= $maks) {
            return $teks;
        }
        $t = mb_substr($teks, 0, $maks);
        $ruang = mb_strrpos($t, ' ');

        return rtrim($ruang !== false && $ruang > $maks * 0.6 ? mb_substr($t, 0, $ruang) : $t, ' ,.;:').'…';
    }

    /** Anggaran bilangan baris bagi teks dengan ~$sebaris aksara setiap baris. */
    private function barisAnggaran(string $teks, int $sebaris): int
    {
        return max(1, (int) ceil(mb_strlen($teks) / max(1, $sebaris)));
    }

    /** @param list<string> $baris */
    private function teks(Slide $s, array $baris, int $x, int $y, int $w, int $h, int $saiz, string $warna, bool $bold = false, string $align = Alignment::HORIZONTAL_LEFT): RichText
    {
        $t = $s->createRichTextShape();
        $t->setOffsetX($x)->setOffsetY($y)->setWidth($w)->setHeight($h);
        $t->setAutoFit(RichText::AUTOFIT_NOAUTOFIT);
        $t->setInsetLeft(0)->setInsetRight(0)->setInsetTop(0)->setInsetBottom(0);
        foreach ($baris as $i => $line) {
            $para = $i === 0 ? $t->getActiveParagraph() : $t->createParagraph();
            $para->getAlignment()->setHorizontal($align)->setVertical(Alignment::VERTICAL_TOP);
            $run = $para->createTextRun($line);
            $run->getFont()->setName(self::FONT)->setSize($saiz)->setBold($bold)->setColor(new Color($warna));
        }

        return $t;
    }

    /** Bentuk berwarna padu tanpa garis luar. */
    private function kotak(Slide $s, int $x, int $y, int $w, int $h, string $warna, string $jenis = AutoShape::TYPE_RECTANGLE): AutoShape
    {
        $k = (new AutoShape)->setType($jenis);
        $k->setOffsetX($x)->setOffsetY($y)->setWidth($w)->setHeight($h);
        $k->getFill()?->setFillType(Fill::FILL_SOLID)->setStartColor(new Color($warna))->setEndColor(new Color($warna));
        $k->getOutline()->getFill()->setFillType(Fill::FILL_NONE);
        $s->addShape($k);

        return $k;
    }

    /** @param array<string, int> $data */
    private function carta(Slide $s, string $tajuk, array $data, int $x, int $y, int $w, int $h): void
    {
        $c = $s->createChartShape();
        $c->setResizeProportional(false)->setOffsetX($x)->setOffsetY($y)->setWidth($w)->setHeight($h);
        $c->getTitle()->setVisible(false);
        $c->getLegend()->setVisible(false);
        $bar = new Bar;
        $bar->setBarDirection(Bar::DIRECTION_HORIZONTAL);
        $bar->setGapWidthPercent(50);
        // PowerPoint melukis kategori bar mendatar dari bawah ke atas: terbalikkan supaya terbesar di atas
        $series = new Series($tajuk, array_map('strval', array_reverse($data ?: ['-' => 0], true)));
        $series->setShowValue(true)->setShowSeriesName(false)->setShowCategoryName(false)->setShowLegendKey(false)
            ->setLabelPosition(Series::LABEL_OUTSIDEEND);
        $series->getFont()?->setName(self::FONT)->setSize(11)->setBold(true)->setColor(new Color(self::TEKS));
        $series->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color($this->aksen))->setEndColor(new Color($this->aksen));
        $bar->addSeries($series);
        $c->getPlotArea()->setType($bar);
        // Nilai sudah dilabel pada bar: paksi nilai disembunyikan; tiada tajuk paksi
        $c->getPlotArea()->getAxisX()->setTitle('')->getFont()?->setName(self::FONT)->setSize(10)->setColor(new Color(self::TEKS));
        $c->getPlotArea()->getAxisY()->setTitle('')->setIsVisible(false);
    }

    /** @param list<array{0: string, 1: int, 2: int}> $fail */
    private function gridPenuh(Slide $s, array $fail, int $x, int $y, int $w, int $h, string $dir): void
    {
        $n = count($fail);
        if ($n === 0) {
            return;
        }
        $lajur = $n <= 2 ? $n : ($n <= 4 ? 2 : 3);
        $baris = (int) ceil($n / $lajur);
        $gap = 8;
        $cw = intdiv($w - ($lajur - 1) * $gap, $lajur);
        $ch = intdiv($h - ($baris - 1) * $gap, $baris);
        foreach ($fail as $i => $f) {
            $this->gambarPenuh($s, $f, $x + ($i % $lajur) * ($cw + $gap), $y + intdiv($i, $lajur) * ($ch + $gap), $cw, $ch, $dir);
        }
    }

    /**
     * Gambar memenuhi kotak sepenuhnya (dipotong di tengah, gaya "cover").
     *
     * @param  array{0: string, 1: int, 2: int}  $f
     */
    private function gambarPenuh(Slide $s, array $f, int $x, int $y, int $w, int $h, string $dir): void
    {
        $out = "{$dir}/c-".substr(md5("{$f[0]}-{$w}-{$h}"), 0, 12).'.jpg';
        if (! is_file($out)) {
            // 2x resolusi paparan supaya tajam bila ditayang
            (new ImageManager(new Driver))->decodePath($f[0])->cover($w * 2, $h * 2)->encode(new JpegEncoder(quality: 82))->save($out);
        }
        $this->letakGambar($s, [$out, $w * 2, $h * 2], $x, $y, $w, $h);
    }

    /**
     * Letak gambar dalam kotak, kekal nisbah, di tengah (atau kiri).
     *
     * @param  array{0: string, 1: int, 2: int}  $f
     */
    private function letakGambar(Slide $s, array $f, int $x, int $y, int $w, int $h, bool $kiri = false): void
    {
        [$path, $iw, $ih] = $f;
        $skala = min($w / max($iw, 1), $h / max($ih, 1));
        $gw = max(1, (int) round($iw * $skala));
        $gh = max(1, (int) round($ih * $skala));
        $g = (new Gambar)->setPath($path);
        $g->setResizeProportional(false)->setWidth($gw)->setHeight($gh);
        $g->setOffsetX($kiri ? $x : $x + intdiv($w - $gw, 2))->setOffsetY($y + intdiv($h - $gh, 2));
        $s->addShape($g);
    }

    /** @return array{0: string, 1: int, 2: int}|null */
    private function gambarBahan(Bahan $b, string $dir): ?array
    {
        return $this->muatGambar($b->storage_key, "{$dir}/b-{$b->id}", 1600)
            ?? ($b->thumbnail_key ? $this->muatGambar($b->thumbnail_key, "{$dir}/t-{$b->id}", 1600) : null);
    }

    /**
     * Muat turun & kecilkan gambar (orientasi EXIF dibetulkan). null jika gagal dibaca (cth. HEIC).
     *
     * @return array{0: string, 1: int, 2: int}|null
     */
    private function muatGambar(string $key, string $base, int $maks, bool $png = false): ?array
    {
        try {
            $src = "{$base}.src";
            $this->storage->download($key, $src);
            $img = (new ImageManager(new Driver))->decodePath($src)->scaleDown($maks, $maks);
            $out = $png ? "{$base}.png" : "{$base}.jpg";
            $png ? $img->encode(new PngEncoder)->save($out) : $img->encode(new JpegEncoder(quality: 82))->save($out);
            @unlink($src);

            return [$out, $img->width(), $img->height()];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * PhpPresentation menulis video dengan fail video sebagai imej poster (PowerPoint boleh menganggapnya rosak).
     * Gantikan dengan imej poster sebenar (atau imej hitam) dalam pakej .pptx.
     */
    private function betulkanPosterVideo(string $pptx): void
    {
        $zip = new ZipArchive;
        if ($zip->open($pptx) !== true) {
            return;
        }
        $hitam = null;
        $n = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (! preg_match('#^ppt/slides/(slide\d+)\.xml$#', $name, $m)) {
                continue;
            }
            $xml = (string) $zip->getFromName($name);
            if (! str_contains($xml, 'videoFile')) {
                continue;
            }
            $relsName = "ppt/slides/_rels/{$m[1]}.xml.rels";
            $rels = (string) $zip->getFromName($relsName);
            $xml = (string) preg_replace_callback(
                '#(<p:pic>.*?name="(video-[0-9a-z]+)".*?<a:blip r:embed=")(rId\d+)(")#s',
                function (array $mm) use (&$rels, &$n, &$hitam, $zip) {
                    $poster = $this->poster[$mm[2]] ?? ($hitam ??= $this->imejHitam());
                    $file = 'poster-'.(++$n).'.'.pathinfo($poster[0], PATHINFO_EXTENSION);
                    $zip->addFile($poster[0], "ppt/media/{$file}");
                    $rid = 'rIdPoster'.$n;
                    $rels = str_replace('</Relationships>', '<Relationship Id="'.$rid.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/'.$file.'"/></Relationships>', $rels);

                    return $mm[1].$rid.$mm[4];
                },
                $xml,
            );
            $zip->addFromString($name, $xml);
            $zip->addFromString($relsName, $rels);
        }
        if ($n > 0) {
            $types = (string) $zip->getFromName('[Content_Types].xml');
            foreach (['jpg' => 'image/jpeg', 'png' => 'image/png'] as $ext => $mime) {
                if (! preg_match('#Extension="'.$ext.'"#i', $types)) {
                    $types = str_replace('</Types>', '<Default Extension="'.$ext.'" ContentType="'.$mime.'"/></Types>', $types);
                }
            }
            $zip->addFromString('[Content_Types].xml', $types);
        }
        $zip->close();
    }

    /** @return array{0: string, 1: int, 2: int} */
    private function imejHitam(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'poster').'.png';
        (new ImageManager(new Driver))->createImage(640, 360)->fill('000000')->encode(new PngEncoder)->save($path);

        return [$path, 640, 360];
    }
}
