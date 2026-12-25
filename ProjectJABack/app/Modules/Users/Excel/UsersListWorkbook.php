<?php

namespace App\Modules\Users\Excel;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

final class UsersListWorkbook
{
    /** @var list<string> */
    public const HEADERS = [
        'Nombre',
        'Correo',
        'Tipo de identificación',
        'Identificación',
        'Celular',
        'Roles',
        'Estado',
        'Organizaciones',
        'Clubes',
    ];

    /**
     * @param  list<list<string>>  $rows
     */
    public function build(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Usuarios');

        foreach (self::HEADERS as $index => $header) {
            $sheet->setCellValue([$index + 1, 1], $header);
        }

        $lastColumn = count(self::HEADERS);
        $sheet->getStyle([1, 1, $lastColumn, 1])->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '217346'],
            ],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);

        foreach ($rows as $rowIndex => $row) {
            foreach ($row as $columnIndex => $value) {
                $sheet->setCellValue([$columnIndex + 1, $rowIndex + 2], $value);
            }
        }

        foreach (range(1, $lastColumn) as $column) {
            $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
        }

        $sheet->freezePane('A2');
        $sheet->setAutoFilter([1, 1, $lastColumn, max(1, count($rows) + 1)]);

        $tmp = tempnam(sys_get_temp_dir(), 'usuarios-').'.xlsx';
        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save($tmp);
        $spreadsheet->disconnectWorksheets();

        $contents = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $contents;
    }
}
