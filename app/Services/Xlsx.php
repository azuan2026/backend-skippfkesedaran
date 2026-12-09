<?php

namespace App\Services;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Penjana fail Excel ringkas: beberapa helaian, baris tajuk tebal. */
final class Xlsx
{
    /** @var list<array{nama: string, baris: list<list<scalar|null>>}> */
    private array $helaian = [];

    /** @param list<list<scalar|null>> $baris baris pertama = tajuk lajur */
    public function helaian(string $nama, array $baris): self
    {
        // Nama helaian Excel: maks 31 aksara, tanpa : \ / ? * [ ]
        $this->helaian[] = ['nama' => mb_substr((string) preg_replace('/[:\\\\\/?*\[\]]/', '-', $nama), 0, 31), 'baris' => $baris];

        return $this;
    }

    /**
     * Teks sentiasa ditulis sebagai sel teks: openspout menukar rentetan bermula "=" kepada formula,
     * jadi tajuk event/bahan seperti "=HYPERLINK(...)" boleh menjadi suntikan formula (OWASP A03).
     *
     * @param  list<scalar|null>  $nilai
     */
    public static function baris(array $nilai, ?Style $gaya = null): Row
    {
        return new Row(array_map(
            fn ($v) => is_string($v) ? new StringCell($v, $gaya) : Cell::fromValue($v, $gaya),
            $nilai,
        ));
    }

    public function muatTurun(string $namaFail): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $writer = new Writer(new Options(DEFAULT_COLUMN_WIDTH: 20));
        $writer->openToFile($path);
        $tebal = (new Style)->withFontBold(true);
        foreach ($this->helaian as $i => $h) {
            $sheet = $i === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($h['nama']);
            foreach ($h['baris'] as $j => $baris) {
                $writer->addRow(self::baris($baris, $j === 0 ? $tebal : null));
            }
        }
        $writer->close();

        return response()->download($path, $namaFail, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }
}
