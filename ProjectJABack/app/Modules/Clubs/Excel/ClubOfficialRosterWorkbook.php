<?php

namespace App\Modules\Clubs\Excel;

use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

final class ClubOfficialRosterWorkbook
{
    /** @var list<string> */
    private array $tempImages = [];

    /**
     * @param  array{
     *   asociacion?: string|null,
     *   club: string,
     *   distrito?: string|null,
     *   iglesia?: string|null,
     *   anio?: string|null,
     *   pastor?: string|null,
     *   tipo_club?: string|null,
     *   evento?: string|null,
     *   evento_id?: int|null,
     *   organizacion_id?: int|null,
     *   club_logo_path?: string|null,
     *   evento_logo_path?: string|null,
     *   precio_inscripcion?: float|int,
     *   precio_directiva?: float|int,
     *   seguro_valor?: float|int,
     *   descuentos?: list<array<string, mixed>>
     * }  $header
     * @param  list<array<string, mixed>>  $rows
     */
    public function build(array $header, array $rows): string
    {
        $totalRows = max(count($rows), ClubOfficialRosterCatalog::EMPTY_ROWS);
        $firstData = ClubOfficialRosterCatalog::FIRST_DATA_ROW;
        $lastData = $firstData + $totalRows - 1;
        $descuentos = $this->descuentosFromHeader($header);

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Listado oficial');
        $sheet->getPageSetup()->setFitToPage(true);
        $sheet->getPageSetup()->setFitToWidth(1);
        $sheet->getPageSetup()->setFitToHeight(1);
        $sheet->setShowGridlines(true);
        $this->writeHiddenLists($spreadsheet, $descuentos);
        $this->writeTarifas($spreadsheet, $header, $descuentos);
        $this->writeOrigin($spreadsheet, $header);
        $this->writeBanner($sheet, $header, $firstData, $lastData);
        $this->writeColumnHeaders($sheet);
        $this->writeRows($sheet, $rows, $descuentos);
        $this->applyValidations($sheet, $lastData, $descuentos);
        $this->embedLogos($sheet, $header['club_logo_path'] ?? null, $header['evento_logo_path'] ?? null);

        $tmp = tempnam(sys_get_temp_dir(), 'listado-oficial-').'.xlsx';
        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->setPreCalculateFormulas(true);
        $writer->save($tmp);
        $spreadsheet->disconnectWorksheets();

        $contents = (string) file_get_contents($tmp);
        @unlink($tmp);
        $this->cleanupTempImages();

        return $contents;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function parse(string $path): array
    {
        $spreadsheet = IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();
        $headerRow = $this->detectHeaderRow($sheet);
        $rows = [];
        $highest = max($sheet->getHighestRow(), $headerRow + 1);

        for ($row = $headerRow + 1; $row <= $highest; $row++) {
            $nombre1 = $this->cellString($sheet, ClubOfficialRosterCatalog::COL_NOMBRE1.$row);
            $apellido1 = $this->cellString($sheet, ClubOfficialRosterCatalog::COL_APELLIDO1.$row);
            $identificacion = $this->cellString($sheet, ClubOfficialRosterCatalog::COL_IDENTIFICACION.$row);
            if ($nombre1 === '' && $apellido1 === '' && $identificacion === '') {
                continue;
            }

            try {
                $fechaNacimiento = $this->cellDate($sheet, ClubOfficialRosterCatalog::COL_FECHA_NACIMIENTO.$row);
                $fechaError = null;
            } catch (\InvalidArgumentException $exception) {
                $fechaNacimiento = null;
                $fechaError = $exception->getMessage();
            }

            $rows[] = [
                'row' => $row,
                'nombre1' => $nombre1,
                'nombre2' => $this->cellString($sheet, ClubOfficialRosterCatalog::COL_NOMBRE2.$row) ?: null,
                'apellido1' => $apellido1,
                'apellido2' => $this->cellString($sheet, ClubOfficialRosterCatalog::COL_APELLIDO2.$row) ?: null,
                'tipo_identificacion' => ClubOfficialRosterCatalog::normalizeTipoIdentificacion(
                    $this->cellString($sheet, ClubOfficialRosterCatalog::COL_TIPO_ID.$row)
                ),
                'identificacion' => $identificacion,
                'fecha_nacimiento' => $fechaNacimiento,
                'fecha_error' => $fechaError,
                'rol' => $this->cellString($sheet, ClubOfficialRosterCatalog::COL_ROL.$row),
                'descuento' => $this->cellString($sheet, ClubOfficialRosterCatalog::COL_DESCUENTO.$row),
                'discapacidad' => ClubOfficialRosterCatalog::normalizeSiNo(
                    $this->cellString($sheet, ClubOfficialRosterCatalog::COL_DISCAPACIDAD.$row)
                ),
                'tipo_sangre' => ClubOfficialRosterCatalog::normalizeTipoSangre(
                    $this->cellString($sheet, ClubOfficialRosterCatalog::COL_TIPO_SANGRE.$row)
                ),
                'rh' => ClubOfficialRosterCatalog::normalizeRh(
                    $this->cellString($sheet, ClubOfficialRosterCatalog::COL_RH.$row)
                ),
                'inscripcion' => ClubOfficialRosterCatalog::normalizeSiNo(
                    $this->cellString($sheet, ClubOfficialRosterCatalog::COL_INSCRIPCION.$row),
                    true
                ),
                'seguro' => ClubOfficialRosterCatalog::normalizeSiNo(
                    $this->cellString($sheet, ClubOfficialRosterCatalog::COL_SEGURO.$row)
                ),
                'persona_id' => $this->cellInt($sheet, ClubOfficialRosterCatalog::COL_PERSONA_ID.$row),
            ];
        }

        $spreadsheet->disconnectWorksheets();

        return $rows;
    }

    /**
     * @return array{evento_id: int, organizacion_id: int, evento: string, club: string}|null
     */
    public function origin(string $path): ?array
    {
        $spreadsheet = IOFactory::load($path);
        try {
            $sheet = $spreadsheet->getSheetByName(ClubOfficialRosterCatalog::ORIGIN_SHEET);
            if ($sheet === null) {
                return null;
            }
            $eventoId = (int) $sheet->getCell('B1')->getValue();
            $organizacionId = (int) $sheet->getCell('B2')->getValue();
            if ($eventoId <= 0 || $organizacionId <= 0) {
                return null;
            }

            return [
                'evento_id' => $eventoId,
                'organizacion_id' => $organizacionId,
                'evento' => trim((string) $sheet->getCell('B3')->getValue()),
                'club' => trim((string) $sheet->getCell('B4')->getValue()),
            ];
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    /**
     * @param  array<string, mixed>  $header
     */
    private function writeBanner(Worksheet $sheet, array $header, int $firstData, int $lastData): void
    {
        $sheet->mergeCells('A1:B2');
        $sheet->mergeCells('Q1:R2');
        $sheet->mergeCells('C1:P1');
        $sheet->setCellValue('C1', ClubOfficialRosterCatalog::TITLE);
        $sheet->getStyle('C1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => '1B365D']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(62.1);
        $sheet->getRowDimension(2)->setRowHeight(18);

        $sheet->mergeCells('C2:P2');
        $asociacion = trim((string) ($header['asociacion'] ?? ''));
        $sheet->setCellValue('C2', $asociacion !== ''
            ? 'MINISTERIOS JUVENILES — '.$asociacion
            : 'MINISTERIOS JUVENILES');
        $sheet->getStyle('C2')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '1B365D']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $evento = trim((string) ($header['evento'] ?? ''));
        $sheet->mergeCells('C3:O3');
        $sheet->setCellValue('C3', $evento !== '' ? 'Evento: '.$evento : '');
        $sheet->getStyle('C3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->setCellValue('C4', 'Nombre del Club:');
        $sheet->mergeCells('D4:G4');
        $sheet->setCellValue('D4', $header['club'] ?? '');
        $sheet->setCellValue('C5', 'Distrito:');
        $sheet->mergeCells('D5:G5');
        $sheet->setCellValue('D5', $header['distrito'] ?? '');
        $sheet->setCellValue('C6', 'Iglesia local:');
        $sheet->mergeCells('D6:G6');
        $sheet->setCellValue('D6', $header['iglesia'] ?? '');
        $sheet->mergeCells('L4:M4');
        $sheet->setCellValue('L4', 'Año:');
        $sheet->mergeCells('N4:O4');
        $sheet->setCellValue('N4', $header['anio'] ?? '');
        $sheet->mergeCells('L5:M5');
        $sheet->setCellValue('L5', 'Pastor:');
        $sheet->mergeCells('N5:O5');
        $sheet->setCellValue('N5', $header['pastor'] ?? '');
        $sheet->mergeCells('L6:M6');
        $sheet->setCellValue('L6', 'Tipo de Club (AV, CQ, GM):');
        $sheet->setCellValue('N6', $header['tipo_club'] ?? '');
        $sheet->getStyle('C4:C6')->getFont()->setBold(true);
        $sheet->getStyle('L4:L6')->getFont()->setBold(true);
        $sheet->getStyle('D4:G6')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('N4:O5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $this->writeHeaderTotals($sheet, $firstData, $lastData);

        $sheet->mergeCells('A7:O7');
        $sheet->setCellValue(
            'A7',
            'Usa las listas desplegables. La fecha de nacimiento es una celda de fecha (DD/MM/AAAA). El total de cada fila suma inscripción y seguro. Los totales de cabecera solo cuentan quienes marcan SI.'
        );
        $sheet->getStyle('A7')->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('5B6B82');
        $sheet->getStyle('A7')->getAlignment()->setWrapText(true);
        $sheet->getRowDimension(7)->setRowHeight(26.25);
    }

    private function writeHeaderTotals(Worksheet $sheet, int $firstData, int $lastData): void
    {
        $inscripcionRange = ClubOfficialRosterCatalog::COL_VALOR_INSCRIPCION.$firstData.':'.ClubOfficialRosterCatalog::COL_VALOR_INSCRIPCION.$lastData;
        $seguroRange = ClubOfficialRosterCatalog::COL_VALOR_SEGURO.$firstData.':'.ClubOfficialRosterCatalog::COL_VALOR_SEGURO.$lastData;
        $totalRange = ClubOfficialRosterCatalog::COL_TOTAL.$firstData.':'.ClubOfficialRosterCatalog::COL_TOTAL.$lastData;

        $sheet->mergeCells('Q3:R3');
        $sheet->setCellValue('Q3', 'TOTAL');
        $sheet->getStyle('Q3')->applyFromArray([
            'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => '1F4E79']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->mergeCells('Q4:R5');
        $sheet->setCellValue('Q4', '=SUM('.$totalRange.')');
        $sheet->getStyle('Q4')->applyFromArray([
            'font' => ['bold' => true, 'size' => 26, 'color' => ['rgb' => '1F4E79']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getStyle('Q4')->getNumberFormat()->setFormatCode('"$"#,##0');

        $sheet->setCellValue('P6', 'TOTAL INSCRIPCIÓN');
        $sheet->setCellValue('Q6', 'TOTAL  SEGURO');
        $sheet->getStyle('P6:Q6')->applyFromArray([
            'font' => ['bold' => true, 'size' => 8, 'color' => ['rgb' => '1F4E79']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->setCellValue('P7', '=SUM('.$inscripcionRange.')');
        $sheet->setCellValue('Q7', '=SUM('.$seguroRange.')');
        $sheet->getStyle('P7:Q7')->applyFromArray([
            'font' => ['bold' => true, 'size' => 11],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getStyle('P7:Q7')->getNumberFormat()->setFormatCode('"$"#,##0');

        $sheet->getRowDimension(4)->setRowHeight(21.95);
        $sheet->getRowDimension(5)->setRowHeight(21.95);
        $sheet->getRowDimension(6)->setRowHeight(21.95);
    }

    private function writeColumnHeaders(Worksheet $sheet): void
    {
        $row = ClubOfficialRosterCatalog::HEADER_ROW;
        foreach (ClubOfficialRosterCatalog::HEADERS as $index => $label) {
            $col = chr(ord('A') + $index);
            $sheet->setCellValue($col.$row, $label);
        }
        $range = 'A'.$row.':'.ClubOfficialRosterCatalog::LAST_COL.$row;
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 9],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E79']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']]],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(32.1);
        $sheet->freezePane('A'.ClubOfficialRosterCatalog::FIRST_DATA_ROW);
        $sheet->setAutoFilter($range);

        foreach (ClubOfficialRosterCatalog::columnWidths() as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $sheet->setCellValue(ClubOfficialRosterCatalog::COL_PERSONA_ID.$row, 'persona_id');
        $sheet->getColumnDimension(ClubOfficialRosterCatalog::COL_PERSONA_ID)->setVisible(false);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $descuentos
     */
    private function writeRows(Worksheet $sheet, array $rows, array $descuentos): void
    {
        $total = max(count($rows), ClubOfficialRosterCatalog::EMPTY_ROWS);
        $discountLast = 1 + count($descuentos);
        $roleLast = count(ClubOfficialRosterCatalog::ROLES);
        for ($i = 0; $i < $total; $i++) {
            $excelRow = ClubOfficialRosterCatalog::FIRST_DATA_ROW + $i;
            $sheet->setCellValue(ClubOfficialRosterCatalog::COL_INDEX.$excelRow, $i + 1);
            $data = $rows[$i] ?? null;
            if ($data !== null) {
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_NOMBRE1.$excelRow, $data['nombre1'] ?? '');
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_NOMBRE2.$excelRow, $data['nombre2'] ?? '');
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_APELLIDO1.$excelRow, $data['apellido1'] ?? '');
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_APELLIDO2.$excelRow, $data['apellido2'] ?? '');
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_TIPO_ID.$excelRow, $data['tipo_identificacion'] ?? 'CC');
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_IDENTIFICACION.$excelRow, $data['identificacion'] ?? '');
                $fecha = $data['fecha_nacimiento'] ?? null;
                if (is_string($fecha) && $fecha !== '') {
                    $sheet->setCellValue(
                        ClubOfficialRosterCatalog::COL_FECHA_NACIMIENTO.$excelRow,
                        ExcelDate::PHPToExcel(Carbon::parse($fecha))
                    );
                }
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_ROL.$excelRow, $data['rol'] ?? 'Integrante');
                $sheet->setCellValue(
                    ClubOfficialRosterCatalog::COL_DISCAPACIDAD.$excelRow,
                    ClubOfficialRosterCatalog::siNo((bool) ($data['discapacidad'] ?? false))
                );
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_TIPO_SANGRE.$excelRow, $data['tipo_sangre'] ?? '');
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_RH.$excelRow, $data['rh'] ?? '');
                $sheet->setCellValue(
                    ClubOfficialRosterCatalog::COL_INSCRIPCION.$excelRow,
                    ClubOfficialRosterCatalog::siNo((bool) ($data['inscripcion'] ?? false))
                );
                $sheet->setCellValue(
                    ClubOfficialRosterCatalog::COL_SEGURO.$excelRow,
                    ClubOfficialRosterCatalog::siNo((bool) ($data['seguro'] ?? false))
                );
                $personaId = (int) ($data['persona_id'] ?? 0);
                if ($personaId > 0) {
                    $sheet->setCellValue(ClubOfficialRosterCatalog::COL_PERSONA_ID.$excelRow, $personaId);
                }
            } else {
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_TIPO_ID.$excelRow, 'CC');
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_ROL.$excelRow, 'Integrante');
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_DISCAPACIDAD.$excelRow, 'NO');
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_INSCRIPCION.$excelRow, 'NO');
                $sheet->setCellValue(ClubOfficialRosterCatalog::COL_SEGURO.$excelRow, 'NO');
            }
            $this->writeRowFormulas($sheet, $excelRow, $roleLast, $discountLast);
            if ($i % 2 === 1) {
                $sheet->getStyle('A'.$excelRow.':'.ClubOfficialRosterCatalog::LAST_COL.$excelRow)
                    ->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()
                    ->setRGB('EEECE1');
            }
        }

        $last = ClubOfficialRosterCatalog::FIRST_DATA_ROW + $total - 1;
        $sheet->getStyle('A'.ClubOfficialRosterCatalog::FIRST_DATA_ROW.':'.ClubOfficialRosterCatalog::LAST_COL.$last)
            ->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => 'B4C1D4']]],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            ]);
        $sheet->getStyle(ClubOfficialRosterCatalog::COL_FECHA_NACIMIENTO.ClubOfficialRosterCatalog::FIRST_DATA_ROW.':'.ClubOfficialRosterCatalog::COL_FECHA_NACIMIENTO.$last)
            ->getNumberFormat()
            ->setFormatCode('dd/mm/yyyy');
        $sheet->getStyle(ClubOfficialRosterCatalog::COL_VALOR_INSCRIPCION.ClubOfficialRosterCatalog::FIRST_DATA_ROW.':'.ClubOfficialRosterCatalog::COL_TOTAL.$last)
            ->getNumberFormat()
            ->setFormatCode('"$"#,##0');
    }

    private function writeRowFormulas(Worksheet $sheet, int $excelRow, int $roleLast, int $discountLast): void
    {
        $rol = ClubOfficialRosterCatalog::COL_ROL.$excelRow;
        $nombre = ClubOfficialRosterCatalog::COL_NOMBRE1.$excelRow;
        $inscripcion = ClubOfficialRosterCatalog::COL_INSCRIPCION.$excelRow;
        $seguro = ClubOfficialRosterCatalog::COL_SEGURO.$excelRow;
        $descuento = ClubOfficialRosterCatalog::COL_DESCUENTO.$excelRow;
        $valorInscripcion = ClubOfficialRosterCatalog::COL_VALOR_INSCRIPCION.$excelRow;
        $valorSeguro = ClubOfficialRosterCatalog::COL_VALOR_SEGURO.$excelRow;
        $total = ClubOfficialRosterCatalog::COL_TOTAL.$excelRow;
        $sinDescuento = ClubOfficialRosterCatalog::SIN_DESCUENTO;

        $sheet->setCellValue(
            $descuento,
            '=IFERROR(VLOOKUP('.$rol.',Tarifas!$G$1:$H$'.$roleLast.',2,FALSE),"'.$sinDescuento.'")'
        );
        $base = 'IF('.$rol.'="Integrante",Tarifas!$B$1,Tarifas!$B$2)';
        $porcentaje = 'IFERROR(VLOOKUP('.$descuento.',Tarifas!$D$1:$E$'.$discountLast.',2,FALSE),0)';
        $sheet->setCellValue(
            $valorInscripcion,
            '=IF(AND('.$inscripcion.'="SI",'.$nombre.'<>""),MAX(0,'.$base.'*(1-'.$porcentaje.'/100)),0)'
        );
        $sheet->setCellValue(
            $valorSeguro,
            '=IF(AND('.$seguro.'="SI",'.$nombre.'<>""),Tarifas!$B$3,0)'
        );
        $sheet->setCellValue($total, '='.$valorInscripcion.'+'.$valorSeguro);
    }

    /**
     * @param  list<array<string, mixed>>  $descuentos
     */
    private function applyValidations(Worksheet $sheet, int $lastRow, array $descuentos): void
    {
        $first = ClubOfficialRosterCatalog::FIRST_DATA_ROW;
        $rolesLast = count(ClubOfficialRosterCatalog::ROLES);
        $discountLast = 1 + count($descuentos);
        $this->listValidation($sheet, ClubOfficialRosterCatalog::COL_TIPO_ID.$first.':'.ClubOfficialRosterCatalog::COL_TIPO_ID.$lastRow, 'Listas!$A$1:$A$6');
        $this->listValidation($sheet, ClubOfficialRosterCatalog::COL_ROL.$first.':'.ClubOfficialRosterCatalog::COL_ROL.$lastRow, 'Listas!$B$1:$B$'.$rolesLast);
        $this->listValidation($sheet, ClubOfficialRosterCatalog::COL_DISCAPACIDAD.$first.':'.ClubOfficialRosterCatalog::COL_DISCAPACIDAD.$lastRow, 'Listas!$C$1:$C$2');
        $this->listValidation($sheet, ClubOfficialRosterCatalog::COL_TIPO_SANGRE.$first.':'.ClubOfficialRosterCatalog::COL_TIPO_SANGRE.$lastRow, 'Listas!$D$1:$D$4');
        $this->listValidation($sheet, ClubOfficialRosterCatalog::COL_RH.$first.':'.ClubOfficialRosterCatalog::COL_RH.$lastRow, 'Listas!$E$1:$E$2');
        $this->listValidation($sheet, ClubOfficialRosterCatalog::COL_INSCRIPCION.$first.':'.ClubOfficialRosterCatalog::COL_INSCRIPCION.$lastRow, 'Listas!$C$1:$C$2');
        $this->listValidation($sheet, ClubOfficialRosterCatalog::COL_SEGURO.$first.':'.ClubOfficialRosterCatalog::COL_SEGURO.$lastRow, 'Listas!$C$1:$C$2');
        $this->listValidation($sheet, ClubOfficialRosterCatalog::COL_DESCUENTO.$first.':'.ClubOfficialRosterCatalog::COL_DESCUENTO.$lastRow, 'Listas!$F$1:$F$'.$discountLast);
        $this->dateValidation($sheet, ClubOfficialRosterCatalog::COL_FECHA_NACIMIENTO.$first.':'.ClubOfficialRosterCatalog::COL_FECHA_NACIMIENTO.$lastRow);
    }

    private function dateValidation(Worksheet $sheet, string $range): void
    {
        $validation = $sheet->getCell(explode(':', $range)[0])->getDataValidation();
        $validation->setType(DataValidation::TYPE_DATE);
        $validation->setErrorStyle(DataValidation::STYLE_STOP);
        $validation->setAllowBlank(true);
        $validation->setShowErrorMessage(true);
        $validation->setShowInputMessage(true);
        $validation->setOperator(DataValidation::OPERATOR_BETWEEN);
        $validation->setFormula1('DATE(1920,1,1)');
        $validation->setFormula2('DATE(2035,12,31)');
        $validation->setErrorTitle('Fecha inválida');
        $validation->setError('Usa una fecha válida (DD/MM/AAAA).');
        $validation->setPromptTitle('Fecha de nacimiento');
        $validation->setPrompt('Escribe o elige la fecha en formato DD/MM/AAAA.');
        $sheet->setDataValidation($range, $validation);
    }

    private function listValidation(Worksheet $sheet, string $range, string $formula): void
    {
        $validation = $sheet->getCell(explode(':', $range)[0])->getDataValidation();
        $validation->setType(DataValidation::TYPE_LIST);
        $validation->setErrorStyle(DataValidation::STYLE_STOP);
        $validation->setAllowBlank(true);
        $validation->setShowDropDown(true);
        $validation->setShowErrorMessage(true);
        $validation->setErrorTitle('Valor no válido');
        $validation->setError('Elige una opción de la lista.');
        $validation->setFormula1($formula);
        $sheet->setDataValidation($range, $validation);
    }

    /**
     * @param  list<array<string, mixed>>  $descuentos
     */
    private function writeHiddenLists(Spreadsheet $spreadsheet, array $descuentos): void
    {
        $lists = $spreadsheet->createSheet();
        $lists->setTitle('Listas');
        foreach (ClubOfficialRosterCatalog::TIPOS_IDENTIFICACION as $i => $value) {
            $lists->setCellValue('A'.($i + 1), $value);
        }
        foreach (ClubOfficialRosterCatalog::ROLES as $i => $value) {
            $lists->setCellValue('B'.($i + 1), $value);
        }
        foreach (ClubOfficialRosterCatalog::SI_NO as $i => $value) {
            $lists->setCellValue('C'.($i + 1), $value);
        }
        foreach (ClubOfficialRosterCatalog::TIPOS_SANGRE as $i => $value) {
            $lists->setCellValue('D'.($i + 1), $value);
        }
        foreach (ClubOfficialRosterCatalog::RH as $i => $value) {
            $lists->setCellValue('E'.($i + 1), $value);
        }
        $lists->setCellValue('F1', ClubOfficialRosterCatalog::SIN_DESCUENTO);
        foreach ($descuentos as $i => $descuento) {
            $lists->setCellValue('F'.($i + 2), ClubOfficialRosterCatalog::discountLabel($descuento));
        }
        $lists->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        $spreadsheet->setActiveSheetIndex(0);
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  list<array<string, mixed>>  $descuentos
     */
    private function writeTarifas(Spreadsheet $spreadsheet, array $header, array $descuentos): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Tarifas');
        $sheet->setCellValue('A1', 'precio_inscripcion');
        $sheet->setCellValue('B1', (float) ($header['precio_inscripcion'] ?? 0));
        $sheet->setCellValue('A2', 'precio_directiva');
        $sheet->setCellValue('B2', (float) ($header['precio_directiva'] ?? 0));
        $sheet->setCellValue('A3', 'seguro_valor');
        $sheet->setCellValue('B3', (float) ($header['seguro_valor'] ?? 0));

        $sheet->setCellValue('D1', ClubOfficialRosterCatalog::SIN_DESCUENTO);
        $sheet->setCellValue('E1', 0);
        foreach ($descuentos as $i => $descuento) {
            $sheet->setCellValue('D'.($i + 2), ClubOfficialRosterCatalog::discountLabel($descuento));
            $sheet->setCellValue('E'.($i + 2), (float) ($descuento['porcentaje'] ?? 0));
        }

        foreach (ClubOfficialRosterCatalog::ROLES as $i => $rol) {
            $sheet->setCellValue('G'.($i + 1), $rol);
            $sheet->setCellValue('H'.($i + 1), ClubOfficialRosterCatalog::defaultDiscountLabel($rol, $descuentos));
        }
        $sheet->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        $spreadsheet->setActiveSheetIndex(0);
    }

    /**
     * @param  array<string, mixed>  $header
     */
    private function writeOrigin(Spreadsheet $spreadsheet, array $header): void
    {
        $eventoId = (int) ($header['evento_id'] ?? 0);
        $organizacionId = (int) ($header['organizacion_id'] ?? 0);
        if ($eventoId <= 0 || $organizacionId <= 0) {
            return;
        }

        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle(ClubOfficialRosterCatalog::ORIGIN_SHEET);
        $sheet->setCellValue('A1', 'evento_id');
        $sheet->setCellValue('B1', $eventoId);
        $sheet->setCellValue('A2', 'organizacion_id');
        $sheet->setCellValue('B2', $organizacionId);
        $sheet->setCellValue('A3', 'evento');
        $sheet->setCellValue('B3', (string) ($header['evento'] ?? ''));
        $sheet->setCellValue('A4', 'club');
        $sheet->setCellValue('B4', (string) ($header['club'] ?? ''));
        $sheet->setSheetState(Worksheet::SHEETSTATE_VERYHIDDEN);
        $spreadsheet->setActiveSheetIndex(0);
    }

    /**
     * @param  array<string, mixed>  $header
     * @return list<array<string, mixed>>
     */
    private function descuentosFromHeader(array $header): array
    {
        $descuentos = $header['descuentos'] ?? [];
        if (! is_array($descuentos) || $descuentos === []) {
            return [];
        }

        return array_values(array_filter($descuentos, static fn ($row) => is_array($row)));
    }

    private function embedLogos(Worksheet $sheet, ?string $clubLogo, ?string $eventLogo): void
    {
        $this->addLogo($sheet, $clubLogo, 'Logo club', 'A1', 86, 88, 21, 6);
        $this->addLogo($sheet, $eventLogo, 'Logo evento', 'Q1', 84, 90, 52, 10);
        $sheet->getRowDimension(1)->setRowHeight(62.1);
    }

    private function addLogo(
        Worksheet $sheet,
        ?string $path,
        string $name,
        string $coordinate,
        int $height,
        int $width,
        int $offsetX,
        int $offsetY,
    ): void {
        if (! is_string($path) || $path === '') {
            return;
        }
        $usable = $this->logoPathForExcel($path);
        if ($usable === null) {
            return;
        }
        try {
            $drawing = new Drawing;
            $drawing->setName($name);
            $drawing->setPath($usable);
            $drawing->setResizeProportional(false);
            $drawing->setHeight($height);
            $drawing->setWidth($width);
            $drawing->setCoordinates($coordinate);
            $drawing->setOffsetX($offsetX);
            $drawing->setOffsetY($offsetY);
            $drawing->setWorksheet($sheet);
        } catch (\Throwable) {
        }
    }

    private function logoPathForExcel(string $path): ?string
    {
        if (! is_file($path)) {
            return null;
        }
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'bmp'], true)) {
            return $path;
        }
        $raw = @file_get_contents($path);
        $image = $raw !== false ? @imagecreatefromstring($raw) : false;
        if ($image === false) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'excel-logo-').'.png';
        imagepng($image, $tmp);
        imagedestroy($image);
        $this->tempImages[] = $tmp;

        return $tmp;
    }

    private function cleanupTempImages(): void
    {
        foreach ($this->tempImages as $file) {
            @unlink($file);
        }
        $this->tempImages = [];
    }

    private function detectHeaderRow(Worksheet $sheet): int
    {
        $highest = min($sheet->getHighestRow(), 20);
        for ($row = 1; $row <= $highest; $row++) {
            $value = $this->cellString($sheet, ClubOfficialRosterCatalog::COL_NOMBRE1.$row);
            if (str_contains(mb_strtolower($value), 'primer nombre')) {
                return $row;
            }
        }

        return ClubOfficialRosterCatalog::HEADER_ROW;
    }

    private function cellInt(Worksheet $sheet, string $cell): ?int
    {
        $raw = $sheet->getCell($cell)->getValue();
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_numeric($raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        return null;
    }

    private function cellString(Worksheet $sheet, string $cell): string
    {
        $excelCell = $sheet->getCell($cell);
        $value = $excelCell->getFormattedValue();
        if (is_string($value) && str_starts_with($value, '=')) {
            try {
                $value = $excelCell->getCalculatedValue();
            } catch (\Throwable) {
            }
        }

        return trim((string) $value);
    }

    private function cellDate(Worksheet $sheet, string $cell): ?string
    {
        $raw = $sheet->getCell($cell)->getValue();
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_numeric($raw)) {
            try {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $raw))->toDateString();
            } catch (\Throwable) {
                return null;
            }
        }
        $text = trim((string) $raw);
        foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'd/m/y'] as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $text);
                if ($parsed !== false) {
                    return $parsed->toDateString();
                }
            } catch (\Throwable) {
            }
        }
        try {
            return Carbon::parse($text)->toDateString();
        } catch (\Throwable) {
            throw new \InvalidArgumentException('Fecha de nacimiento inválida (usa DD/MM/AAAA).');
        }
    }
}
