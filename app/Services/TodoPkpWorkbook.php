<?php

namespace App\Services;

use App\User;
use Carbon\Carbon;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Collection;
use RuntimeException;
use ZipArchive;

class TodoPkpWorkbook
{
    private const SHEET = 'xl/worksheets/sheet1.xml';
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    public function make(User $user, Carbon $period, Collection $groups): string
    {
        $path = tempnam(storage_path('app'), 'pkp-');
        if ($path === false) {
            throw new RuntimeException('Berkas sementara PKP tidak dapat dibuat.');
        }

        $zip = new ZipArchive();
        $open = false;
        try {
            if (!copy(resource_path('templates/pkp-bulanan.xlsx'), $path) || $zip->open($path) !== true) {
                throw new RuntimeException('Template Excel PKP tidak dapat dibuka.');
            }
            $open = true;
            $sheet = $this->fillSheet($zip->getFromName(self::SHEET), $user, $period, $groups);
            if (!$zip->addFromString(self::SHEET, $sheet)) {
                throw new RuntimeException('Lembar PKP tidak dapat ditulis.');
            }
            $closed = $zip->close();
            $open = false;
            if (!$closed) {
                throw new RuntimeException('Berkas Excel PKP tidak dapat disimpan.');
            }

            return $path;
        } catch (\Throwable $exception) {
            if ($open) {
                $zip->close();
            }
            unlink($path);
            throw $exception;
        }
    }

    private function fillSheet(string $xml, User $user, Carbon $period, Collection $groups): string
    {
        $document = new DOMDocument();
        $document->loadXML($xml, LIBXML_NONET);
        $sheetRows = $document->getElementsByTagNameNS(self::NS, 'sheetData')->item(0);
        $sheetMerges = $document->getElementsByTagNameNS(self::NS, 'mergeCells')->item(0);
        $prototypes = [];
        $merges = [];
        while ($sheetRows->firstChild) {
            $row = $sheetRows->removeChild($sheetRows->firstChild);
            if ($row instanceof DOMElement) {
                $prototypes[$row->getAttribute('r')] = $row;
            }
        }
        while ($sheetMerges->firstChild) {
            $merge = $sheetMerges->removeChild($sheetMerges->firstChild);
            if ($merge instanceof DOMElement) {
                $ref = $merge->getAttribute('ref');
                preg_match('/^[A-Z]+(\d+)/', $ref, $match);
                $merges[$match[1]][] = $ref;
            }
        }

        $number = 0;
        $addRow = function (int $source) use (&$number, $prototypes, $merges, $sheetRows, $sheetMerges) {
            $number++;
            $row = $prototypes[$source]->cloneNode(true);
            $row->setAttribute('r', (string) $number);
            foreach ($row->getElementsByTagNameNS(self::NS, 'c') as $cell) {
                $cell->setAttribute('r', rtrim($cell->getAttribute('r'), '0123456789') . $number);
            }
            foreach ($merges[$source] ?? [] as $ref) {
                $merge = $row->ownerDocument->createElementNS(self::NS, 'mergeCell');
                $merge->setAttribute('ref', preg_replace_callback('/\d+/', function ($match) use ($number, $source) {
                    return $match[0] + $number - $source;
                }, $ref));
                $sheetMerges->appendChild($merge);
            }
            $sheetRows->appendChild($row);

            return $row;
        };

        $header = [
            3 => ['A' => $this->employeeCategory($user)],
            4 => ['A' => 'Bulan : ' . $period->translatedFormat('F Y')],
            6 => ['C' => $user->name],
            7 => ['C' => $user->nip],
            8 => ['C' => $user->golongan_ruang],
            9 => ['C' => $user->jabatan_keterangan ?: optional($user->jabatan)->nama],
            10 => ['C' => $user->satuan_kerja ?: 'Pengadilan Tinggi Agama Papua Barat'],
        ];
        foreach (range(1, 11) as $source) {
            $this->writeCells($addRow($source), $header[$source] ?? []);
        }

        $results = [];
        foreach ($groups as $rhk => $tasks) {
            $heading = $addRow(12);
            $rhkRow = $number;
            $this->writeCells($heading, ['C' => (string) $rhk]);
            $this->wrapRow($heading, (string) $rhk, 115);
            foreach ([13, 14, 15] as $source) {
                $addRow($source);
            }
            $firstTask = $number + 1;
            foreach ($tasks->values() as $index => $task) {
                $row = $addRow(16);
                $achievement = $task->achievement;
                $this->writeCells($row, [
                    'A' => $index + 1, 'B' => $task->title, 'E' => $this->numeric($task->target_credit),
                    'F' => $this->numeric($task->target_quantity), 'G' => $task->unit,
                    'H' => $this->numeric($task->target_quality), 'I' => $this->numeric($task->actual_credit),
                    'J' => $this->numeric($task->actual_quantity), 'L' => $this->numeric($task->actual_quality),
                ], [
                    'K' => ['IF(J' . $number . '="","",G' . $number . ')', $task->unit],
                    'M' => ['IF(OR(H' . $number . '="",L' . $number . '=""),"",H' . $number . '+L' . $number . ')', $achievement === null ? null : $achievement * 2],
                    'N' => ['IF(ISNUMBER(M' . $number . '),M' . $number . '/2,"")', $achievement],
                ]);
                $this->wrapRow($row, $task->title, 53);
            }
            $lastTask = $number;
            $score = $tasks->contains(function ($task) {
                return $task->achievement === null;
            }) ? null : $tasks->avg('achievement');
            $subtotal = $addRow(19);
            $this->writeCells($subtotal, [], $this->averages($firstTask, $lastTask, $score));
            $results[] = ['rhkRow' => $rhkRow, 'scoreRow' => $number, 'name' => (string) $rhk, 'score' => $score];
        }

        foreach ([40, 41, 42, 43] as $source) {
            $addRow($source);
        }
        $firstSummary = $number + 1;
        foreach ($results as $index => $result) {
            $row = $addRow(44);
            $scoreRow = $result['scoreRow'];
            $score = $result['score'];
            $this->writeCells($row, ['A' => $index + 1], [
                'B' => ['C' . $result['rhkRow'], $result['name']],
                'M' => ['IF(ISNUMBER(M' . $scoreRow . '),M' . $scoreRow . ',"")', $score === null ? null : $score * 2],
                'N' => ['IF(ISNUMBER(N' . $scoreRow . '),N' . $scoreRow . ',"")', $score],
            ]);
            $this->wrapRow($row, $result['name'], 117);
        }
        $lastSummary = $number;
        $scores = collect($results)->pluck('score');
        $overall = $scores->containsStrict(null) ? null : $scores->avg();
        $total = $addRow(48);
        $overallCell = 'N' . $number;
        $this->writeCells($total, [], $this->averages($firstSummary, $lastSummary, $overall));
        $ratings = [50 => '(Buruk)', 60 => '(Sedang)', 75 => '(Cukup)'];
        $rating = $overall === null ? null : ($overall <= 90.99 ? '(Baik)' : '(Sangat Baik)');
        foreach (array_reverse($ratings, true) as $cutoff => $label) {
            if ($overall !== null && $overall <= $cutoff) {
                $rating = $label;
            }
        }
        $this->writeCells($addRow(49), [], [
            'N' => [sprintf('IF(%1$s="","",IF(%1$s<=50,"(Buruk)",IF(%1$s<=60,"(Sedang)",IF(%1$s<=75,"(Cukup)",IF(%1$s<=90.99,"(Baik)","(Sangat Baik)")))))', $overallCell), $rating],
        ]);
        $assessor = $user->atasanLangsung;
        $reviewer = optional($assessor)->atasanLangsung;
        foreach (range(50, 56) as $source) {
            $row = $addRow($source);
            $values = [
                50 => ['K' => 'Manokwari, ' . now('Asia/Jayapura')->translatedFormat('j F Y')],
                55 => ['C' => optional($reviewer)->name, 'K' => optional($assessor)->name],
                56 => ['C' => $this->nip($reviewer), 'K' => $this->nip($assessor)],
            ];
            $this->writeCells($row, $values[$source] ?? []);
        }

        $sheetMerges->setAttribute('count', (string) $sheetMerges->childNodes->length);
        $document->getElementsByTagNameNS(self::NS, 'dimension')->item(0)->setAttribute('ref', 'A1:N' . $number);

        return $document->saveXML();
    }

    private function writeCells(DOMElement $row, array $values, array $formulas = []): void
    {
        foreach ($row->getElementsByTagNameNS(self::NS, 'c') as $cell) {
            $column = rtrim($cell->getAttribute('r'), '0123456789');
            if (!array_key_exists($column, $values) && !isset($formulas[$column])) {
                continue;
            }
            while ($cell->firstChild) {
                $cell->removeChild($cell->firstChild);
            }
            $cell->removeAttribute('t');
            if (isset($formulas[$column])) {
                [$formula, $cached] = $formulas[$column];
                if (!is_numeric($cached) || is_string($cached)) {
                    $cell->setAttribute('t', 'str');
                }
                $this->append($cell, 'f', $formula);
                $this->append($cell, 'v', (string) $cached);
            } elseif (is_string($values[$column])) {
                $cell->setAttribute('t', 'inlineStr');
                $inline = $this->append($cell, 'is');
                $this->append($inline, 't', $values[$column])->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            } elseif ($values[$column] !== null) {
                $this->append($cell, 'v', (string) $values[$column]);
            }
        }
    }

    private function append(DOMElement $parent, string $tag, ?string $text = null): DOMElement
    {
        $node = $parent->ownerDocument->createElementNS(self::NS, $tag);
        if ($text !== null) {
            $node->appendChild($parent->ownerDocument->createTextNode(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text)));
        }

        return $parent->appendChild($node);
    }

    private function averages(int $first, int $last, ?float $score): array
    {
        $formulas = [];
        foreach (['M', 'N'] as $column) {
            $range = sprintf('%s%d:%s%d', $column, $first, $column, $last);
            $formulas[$column] = [sprintf('IF(COUNT(%1$s)=ROWS(%1$s),AVERAGE(%1$s),"")', $range), $score === null ? null : ($column === 'M' ? $score * 2 : $score)];
        }

        return $formulas;
    }

    private function numeric($value)
    {
        return $value === null ? null : $value + 0;
    }

    private function wrapRow(DOMElement $row, string $text, int $lineLength): void
    {
        $lines = 0;
        foreach (preg_split('/\R/u', $text) as $line) {
            $lines += max(1, (int) ceil(mb_strlen($line) / $lineLength));
        }
        if ($lines > 1) {
            $row->setAttribute('ht', (string) max((float) $row->getAttribute('ht'), 15 * $lines));
            $row->setAttribute('customHeight', '1');
        }
    }

    private function nip(?User $user): ?string
    {
        return optional($user)->nip ? 'NIP. ' . $user->nip : null;
    }

    private function employeeCategory(User $user): string
    {
        return [
            'PNS' => 'PEGAWAI NEGERI SIPIL',
            'CPNS' => 'CALON PEGAWAI NEGERI SIPIL',
            'PPPK' => 'PEGAWAI PEMERINTAH DENGAN PERJANJIAN KERJA',
        ][strtoupper((string) $user->status_asn)] ?? 'PEGAWAI';
    }
}
