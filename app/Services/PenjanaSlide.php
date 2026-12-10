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

        $this->slideTajuk($this->p->getActiveSlide(), $job->tajuk, $this->tempoh($param, $events));
        if (($param['statistik'] ?? true) && $events->count() > 1) {
            $this->slideStatistik($events, $media);
        }
        foreach ($events as $e) {
            $this->slideEvent($e, $media->get($e->id, collect()), $dir, (bool) ($param['video'] ?? true));
        }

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

    private function slideTajuk(Slide $s, string $tajuk, string $tempoh): void
    {
        $s->setBackground((new BgColor)->setColor(new Color($this->utama)));
        if ($this->logo) {
            $this->letakGambar($s, $this->logo, 60, 50, 220, 90, kiri: true);
        }
        $this->teks($s, [$tajuk], 60, 180, 840, 140, 36, 'FFFFFFFF', bold: true);
        $this->teks($s, [$tempoh], 60, 330, 840, 40, 18, 'FFE5E7EB');
        $this->jalur($s, 60, 395, 120, 5, $this->aksen);
        $this->teks($s, [$this->organisasi, 'Dijana pada '.Masa::tarikh(now())], 60, 430, 840, 60, 12, 'FFD1D5DB');
    }

    /**
     * @param  Collection<int, Event>  $events
     * @param  Collection<string, Collection<int, Bahan>>  $media
     */
    private function slideStatistik(Collection $events, Collection $media): void
    {
        $s = $this->slideBaharu('Ringkasan');
        $peserta = (int) $events->sum(fn (Event $e) => $e->laporan->peserta_sebenar ?? 0);
        $kpi = [
            ['Event', $events->count()],
            ['Peserta dicapai', $peserta],
            ['Daerah', $events->pluck('daerah_id')->unique()->count()],
            ['Bahan dalam laporan', $media->flatten()->count()],
        ];
        foreach ($kpi as $i => [$label, $nilai]) {
            $x = 40 + $i * 222;
            $this->teks($s, [number_format($nilai)], $x, 95, 210, 46, 28, $this->utama, bold: true);
            $this->teks($s, [$label], $x, 140, 210, 24, 11, self::SENYAP);
        }

        $ikutJenis = $events->groupBy(fn (Event $e) => $e->jenisEvent->nama ?? 'Lain-lain')->map->count()->sortDesc();
        $pesertaDaerah = $events->groupBy(fn (Event $e) => $e->daerah->nama ?? '-')
            ->map(fn (Collection $c) => (int) $c->sum(fn (Event $e) => $e->laporan->peserta_sebenar ?? 0))->sortDesc();
        $tajukDaerah = $pesertaDaerah->count() > 8 ? 'Peserta ikut daerah (8 teratas)' : 'Peserta ikut daerah';
        $pesertaDaerah = $pesertaDaerah->take(8);
        $this->carta($s, 'Event ikut jenis', $ikutJenis->all(), 40, 190, 430, 300);
        $this->carta($s, $tajukDaerah, $pesertaDaerah->all(), 490, 190, 430, 300);
    }

    /** @param Collection<int, Bahan> $bahan */
    private function slideEvent(Event $e, Collection $bahan, string $dir, bool $benamVideo): void
    {
        $s = $this->slideBaharu($e->nama);
        $tempat = trim(($e->lokasi->nama ?? $e->tempat ?? '-').($e->daerah ? ", {$e->daerah->nama}" : ''));
        $butiran = [
            ['Tarikh', Masa::julat($e->mula, $e->tamat)],
            ['Lokasi', $tempat],
            ['Jenis', $e->jenisEvent->nama ?? '-'],
            ['PIC', $e->pic->name ?? '-'],
            ['Peserta', $e->laporan ? number_format($e->laporan->peserta_sebenar) : 'Laporan belum dihantar'],
        ];
        $y = 95;
        foreach ($butiran as [$label, $nilai]) {
            $this->teks($s, [$label], 40, $y, 420, 18, 10, self::SENYAP);
            // ~44 aksara sebaris pada 14pt dalam 420pt; maks 2 baris, kotak seterusnya dianjak ke bawah
            $nilai = mb_strimwidth($nilai, 0, 88, '…');
            $baris = mb_strlen($nilai) > 44 ? 2 : 1;
            $this->teks($s, [$nilai], 40, $y + 15, 420, 22 * $baris + 4, 14, self::TEKS, bold: $label === 'Tarikh');
            $y += 48 + ($baris - 1) * 20;
        }
        if ($e->laporan?->ringkasan) {
            $this->teks($s, [mb_strimwidth(preg_replace('/\s+/', ' ', $e->laporan->ringkasan) ?? '', 0, 260, '…')], 40, $y + 4, 420, 110, 11, self::TEKS);
        }

        $gambar = $bahan->filter(fn (Bahan $b) => $b->jenis !== JenisBahan::Video)->values();
        $video = $bahan->filter(fn (Bahan $b) => $b->jenis === JenisBahan::Video)->values();
        $fail = $gambar->map(fn (Bahan $b) => $this->gambarBahan($b, $dir))->filter()->values();

        $this->grid($s, $fail->take(4)->all(), 490, 95, 430, 395, 2);
        foreach ($fail->slice(4)->chunk(6) as $i => $chunk) {
            $g = $this->slideBaharu("{$e->nama} — galeri".($fail->count() > 10 ? ' ('.($i + 2).')' : ''));
            $this->grid($g, $chunk->values()->all(), 40, 95, 880, 395, 3);
        }
        foreach ($video as $v) {
            $this->slideVideo($e, $v, $dir, $benamVideo);
        }
    }

    private function slideVideo(Event $e, Bahan $v, string $dir, bool $benam): void
    {
        $s = $this->slideBaharu("{$e->nama} — video");
        $this->teks($s, [mb_strimwidth($v->tajuk, 0, 90, '…')], 40, 90, 880, 26, 14, self::TEKS, bold: true);
        $poster = $v->thumbnail_key ? $this->muatGambar($v->thumbnail_key, "{$dir}/poster-{$v->id}", 1280) : null;
        $boleh = $benam && $v->saiz <= self::VIDEO_MAX && $v->mime === 'video/mp4';

        [$x, $y, $w, $h] = [160, 125, 640, 360];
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
            $this->teks($s, ['Klik video untuk main (PowerPoint). Google Slides: guna pautan platform.'], 160, 492, 640, 20, 9, self::SENYAP, align: Alignment::HORIZONTAL_CENTER);
        } else {
            if ($poster) {
                $this->letakGambar($s, $poster, $x, $y, $w, $h);
            }
            $sebab = $v->saiz > self::VIDEO_MAX ? 'Video melebihi 50 MB' : 'Video tidak dibenam';
            $this->teks($s, ["{$sebab} — tonton di platform:"], 160, 488, 640, 18, 10, self::SENYAP, align: Alignment::HORIZONTAL_CENTER);
        }
        $url = rtrim((string) config('app.frontend_url'), '/')."/bahan/{$v->id}";
        $link = $this->teks($s, [$url], 160, 504, 640, 20, 10, $this->aksen, align: Alignment::HORIZONTAL_CENTER);
        $link->getHyperlink()->setUrl($url)->setTooltip('Buka video di platform');
    }

    private function slideBaharu(string $tajuk): Slide
    {
        $s = $this->p->createSlide();
        $this->nombor++;
        $band = $this->teks($s, [mb_strimwidth($tajuk, 0, 80, '…')], 0, 0, self::W, 70, 22, 'FFFFFFFF', bold: true);
        $band->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color($this->utama))->setEndColor(new Color($this->utama));
        $band->setInsetLeft(40)->setInsetTop(20);
        $this->jalur($s, 0, 70, self::W, 4, $this->aksen);
        $this->teks($s, [$this->organisasi], 40, 515, 700, 18, 8, self::SENYAP);
        $this->teks($s, [(string) ($this->nombor + 1)], 860, 515, 60, 18, 8, self::SENYAP, align: Alignment::HORIZONTAL_RIGHT);

        return $s;
    }

    // ── Primitif ─────────────────────────────────────────────────────────────

    /** @param list<string> $baris */
    private function teks(Slide $s, array $baris, int $x, int $y, int $w, int $h, int $saiz, string $warna, bool $bold = false, string $align = Alignment::HORIZONTAL_LEFT): RichText
    {
        $t = $s->createRichTextShape();
        $t->setOffsetX($x)->setOffsetY($y)->setWidth($w)->setHeight($h);
        $t->setAutoFit(RichText::AUTOFIT_NOAUTOFIT);
        foreach ($baris as $i => $line) {
            $para = $i === 0 ? $t->getActiveParagraph() : $t->createParagraph();
            $para->getAlignment()->setHorizontal($align)->setVertical(Alignment::VERTICAL_TOP);
            $run = $para->createTextRun($line);
            $run->getFont()->setName(self::FONT)->setSize($saiz)->setBold($bold)->setColor(new Color($warna));
        }

        return $t;
    }

    private function jalur(Slide $s, int $x, int $y, int $w, int $h, string $warna): void
    {
        $r = $s->createRichTextShape();
        $r->setOffsetX($x)->setOffsetY($y)->setWidth($w)->setHeight($h);
        $r->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color($warna))->setEndColor(new Color($warna));
    }

    /** @param array<string, int> $data */
    private function carta(Slide $s, string $tajuk, array $data, int $x, int $y, int $w, int $h): void
    {
        $c = $s->createChartShape();
        $c->setResizeProportional(false)->setOffsetX($x)->setOffsetY($y)->setWidth($w)->setHeight($h);
        $c->getTitle()->setText($tajuk);
        $c->getTitle()->getFont()->setName(self::FONT)->setSize(12)->setBold(true);
        $c->getLegend()->setVisible(false);
        $bar = new Bar;
        $bar->setBarDirection(Bar::DIRECTION_HORIZONTAL);
        $bar->setGapWidthPercent(60);
        // PowerPoint melukis kategori bar mendatar dari bawah ke atas: terbalikkan supaya terbesar di atas
        $series = new Series($tajuk, array_map('strval', array_reverse($data ?: ['-' => 0], true)));
        $series->setShowValue(true)->setShowSeriesName(false)->setShowCategoryName(false)->setShowLegendKey(false)
            ->setLabelPosition(Series::LABEL_OUTSIDEEND);
        $series->getFont()?->setName(self::FONT)->setSize(11)->setColor(new Color(self::TEKS));
        $series->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color($this->aksen))->setEndColor(new Color($this->aksen));
        $bar->addSeries($series);
        $c->getPlotArea()->setType($bar);
        // Nilai sudah dilabel pada bar: paksi nilai disembunyikan; tiada tajuk paksi
        $c->getPlotArea()->getAxisX()->setTitle('')->getFont()?->setName(self::FONT)->setSize(11)->setColor(new Color(self::TEKS));
        $c->getPlotArea()->getAxisY()->setTitle('')->setIsVisible(false);
    }

    /** @param list<array{0: string, 1: int, 2: int}> $fail [laluan, lebar, tinggi] */
    private function grid(Slide $s, array $fail, int $x, int $y, int $w, int $h, int $lajurMaks): void
    {
        $n = count($fail);
        if ($n === 0) {
            return;
        }
        $lajur = min($lajurMaks, $n === 1 ? 1 : max(2, (int) ceil($n / 2)));
        $baris = (int) ceil($n / $lajur);
        $gap = 10;
        $cw = (int) (($w - ($lajur - 1) * $gap) / $lajur);
        $ch = (int) (($h - ($baris - 1) * $gap) / $baris);
        foreach ($fail as $i => $f) {
            $this->letakGambar($s, $f, $x + ($i % $lajur) * ($cw + $gap), $y + intdiv($i, $lajur) * ($ch + $gap), $cw, $ch);
        }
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
