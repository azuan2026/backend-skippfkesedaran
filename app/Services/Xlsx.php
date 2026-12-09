<?php

namespace App\Services;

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
                $writer->addRow($j === 0 ? Row::fromValuesWithStyle($baris, $tebal) : Row::fromValues($baris));
            }
        }
        $writer->close();

        return response()->download($path, $namaFail, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }
}
