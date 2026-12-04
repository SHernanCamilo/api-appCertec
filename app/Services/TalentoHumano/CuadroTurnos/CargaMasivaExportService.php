<?php
namespace App\Services\TalentoHumano\CuadroTurnos;

use App\Models\TalentoHumano\CuadroTurnos\CtPlantilla;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class CargaMasivaExportService
{
    // Colores de marca
    private const AZUL_MARCA   = '1E3A5F';
    private const AZUL_CLARO   = 'DBEAFE';
    private const GRIS_HEADER  = 'F9FAFB';
    private const ROJO_FONDO   = 'FEF2F2';
    private const ROJO_TEXTO   = 'DC2626';
    private const VERDE_FONDO  = 'D1FAE5';
    private const AMARILLO     = 'FEF3C7';
    private const BORDE        = 'E5E7EB';
    private const BORDE_MEDIO  = 'D1D5DB';

    // Dias en espanol abreviados (domingo=0 ... sabado=6)
    private const DIAS_ES = ['Do', 'Lu', 'Ma', 'Mi', 'Ju', 'Vi', 'Sa'];

    // =========================================================================
    // PUNTO DE ENTRADA
    // =========================================================================

    public function generarFormato(int $idUnidad, int $anio, int $mes): Spreadsheet
    {
        $unidad    = DB::table('config_unidades_funcionales')->find($idUnidad);
        $idEmpresa = $unidad->id_empresa ?? null;
        $empleados = $this->obtenerEmpleados($idUnidad);
        $plantillas = $this->obtenerPlantillas($idEmpresa);
        $diasEnMes  = Carbon::create($anio, $mes, 1)->daysInMonth;

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('Jade Plataforma')
            ->setTitle("Turnos {$unidad->nombre} - " . Carbon::create($anio, $mes, 1)->format('m/Y'))
            ->setDescription('Formato de carga masiva de turnos generado por Jade');

        // Hoja 1: Detalle por dia (principal)
        $this->crearHojaDetalleDia($spreadsheet, $empleados, $plantillas, $unidad, $anio, $mes, $diasEnMes);
        // Hoja 2: Llenado rapido
        $this->crearHojaLlenadoRapido($spreadsheet, $empleados, $plantillas, $unidad, $anio, $mes);
        // Hoja 3: Catalogo de codigos
        $this->crearHojaCatalogo($spreadsheet, $plantillas, $unidad->nombre ?? '');

        $spreadsheet->setActiveSheetIndex(0);
        return $spreadsheet;
    }

    // =========================================================================
    // HOJA 1: DETALLE POR DIA
    // =========================================================================

    private function crearHojaDetalleDia(
        Spreadsheet $spreadsheet,
        array $empleados,
        array $plantillas,
        object $unidad,
        int $anio,
        int $mes,
        int $diasEnMes
    ): void {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Detalle por Dia');

        $nombreMes = $this->nombreMes($mes) . ' ' . $anio;
        $lastDataCol = $this->numToCol($diasEnMes + 1); // +1 porque col A=empleado, B=ID oculto

        // ── Fila 1: titulo ───────────────────────────────────────────────────
        $sheet->mergeCells("A1:{$lastDataCol}1");
        $sheet->setCellValue('A1', "CUADRO DE TURNOS  |  {$unidad->nombre}  |  {$nombreMes}");
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::AZUL_MARCA]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(26);

        // ── Fila 2: instruccion ───────────────────────────────────────────────
        $sheet->mergeCells("A2:{$lastDataCol}2");
        $sheet->setCellValue('A2', 'Escribe el codigo de plantilla en cada dia.  "D" = descanso.  Vacio = sin turno.  Consulta los codigos en la hoja "Catalogo".');
        $sheet->getStyle('A2')->applyFromArray([
            'font' => ['italic' => true, 'size' => 9, 'color' => ['rgb' => '374151']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::AZUL_CLARO]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(16);

        // ── Fila 3: cabecera ─────────────────────────────────────────────────
        $headerRow = 4;
        $sheet->setCellValue("A{$headerRow}", 'EMPLEADO');
        $sheet->setCellValue("B{$headerRow}", 'ID');   // oculto

        $domingosCols = [];
        $festivos = $this->obtenerFestivosMes($anio, $mes);

        for ($d = 1; $d <= $diasEnMes; $d++) {
            $col  = $this->numToCol($d + 1);
            $fecha = Carbon::create($anio, $mes, $d);
            $dow   = (int) $fecha->format('w'); // 0=domingo
            $diaLetra = self::DIAS_ES[$dow];

            $sheet->setCellValue("{$col}{$headerRow}", $d . "\n" . $diaLetra);

            // Estilo base header dia
            $style = [
                'font'      => ['bold' => true, 'size' => 8],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'wrapText' => true, 'vertical' => Alignment::VERTICAL_CENTER],
                'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::GRIS_HEADER]],
                'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDE]]],
            ];

            $esFestivo = isset($festivos[$fecha->format('Y-m-d')]);
            $esDomingo = $dow === 0;
            $esSabado  = $dow === 6;

            if ($esFestivo || $esDomingo) {
                $style['font']['color'] = ['rgb' => self::ROJO_TEXTO];
                $style['fill']['startColor']['rgb'] = self::ROJO_FONDO;
                $domingosCols[] = $col;
            } elseif ($esSabado) {
                $style['fill']['startColor']['rgb'] = self::AMARILLO;
            }

            $sheet->getStyle("{$col}{$headerRow}")->applyFromArray($style);
        }

        // Estilo header empleado
        $sheet->getStyle("A{$headerRow}")->applyFromArray([
            'font'      => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::AZUL_MARCA]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDE]]],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(28);

        // ── Filas de datos ────────────────────────────────────────────────────
        $codigosValidos = array_merge(array_column($plantillas, 'codigo'), ['D']);
        $listaValidacion = '"' . implode(',', $codigosValidos) . '"';

        // Mapa codigo => color_hex para colorear celdas al entrar codigo
        $colorPorCodigo = [];
        foreach ($plantillas as $p) {
            $hex = ltrim($p['color_hex'] ?? '', '#');
            if (strlen($hex) === 6) $colorPorCodigo[$p['codigo']] = $hex;
        }

        foreach ($empleados as $i => $emp) {
            $dataRow = $headerRow + 1 + $i;
            $sheet->setCellValue("A{$dataRow}", $emp['nombre']);
            $sheet->setCellValue("B{$dataRow}", $emp['id']);

            // Estilo fila empleado
            $bgRow = ($i % 2 === 0) ? 'FFFFFF' : 'F9FAFB';
            $sheet->getStyle("A{$dataRow}")->applyFromArray([
                'font'      => ['bold' => false, 'size' => 9],
                'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgRow]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
                'borders'   => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDE]]],
            ]);
            $sheet->getRowDimension($dataRow)->setRowHeight(20);

            for ($d = 1; $d <= $diasEnMes; $d++) {
                $col  = $this->numToCol($d + 1);
                $fecha = Carbon::create($anio, $mes, $d);
                $dow   = (int) $fecha->format('w');
                $esFestivo = isset($festivos[$fecha->format('Y-m-d')]);
                $esDomingo = $dow === 0;

                // Fondo de celda segun dia
                if ($esFestivo || $esDomingo) {
                    $bgCelda = 'FEF2F2';
                } elseif ($dow === 6) {
                    $bgCelda = 'FEFCE8';
                } else {
                    $bgCelda = $bgRow;
                }

                $sheet->getStyle("{$col}{$dataRow}")->applyFromArray([
                    'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgCelda]],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    'font'      => ['bold' => true, 'size' => 8],
                    'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDE]]],
                ]);

                // Validacion dropdown
                $val = $sheet->getCell("{$col}{$dataRow}")->getDataValidation();
                $val->setType(DataValidation::TYPE_LIST);
                $val->setErrorStyle(DataValidation::STYLE_WARNING);
                $val->setAllowBlank(true);
                $val->setShowDropDown(true);
                $val->setFormula1($listaValidacion);
                $val->setShowErrorMessage(true);
                $val->setErrorTitle('Codigo no valido');
                $val->setError('Usa un codigo de la hoja "Catalogo". D = descanso. Vacio = sin turno.');
                $val->setShowInputMessage(true);
                $val->setPromptTitle('Turno');
                $val->setPrompt(implode(', ', $codigosValidos));
            }
        }

        // ── Columna ID oculta ────────────────────────────────────────────────
        $sheet->getColumnDimension('B')->setVisible(false);
        $sheet->getColumnDimension('A')->setWidth(30);
        for ($d = 1; $d <= $diasEnMes; $d++) {
            $sheet->getColumnDimension($this->numToCol($d + 1))->setWidth(5.5);
        }

        // ── Leyenda de colores (debajo de la tabla) ───────────────────────────
        $leyendaRow = $headerRow + count($empleados) + 2;
        $sheet->mergeCells("A{$leyendaRow}:C{$leyendaRow}");
        $sheet->setCellValue("A{$leyendaRow}", 'Leyenda de codigos:');
        $sheet->getStyle("A{$leyendaRow}")->getFont()->setBold(true)->setSize(9);

        $col = 'A';
        $leyendaRow++;
        foreach ($plantillas as $p) {
            $hex = ltrim($p['color_hex'] ?? '6366f1', '#');
            if (strlen($hex) !== 6) $hex = '6366f1';
            $sheet->setCellValue("{$col}{$leyendaRow}", $p['codigo']);
            $sheet->getStyle("{$col}{$leyendaRow}")->applyFromArray([
                'font'      => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
                'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => strtoupper($hex)]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDE]]],
            ]);
            $nextCol = chr(ord($col) + 1);
            $sheet->mergeCells("{$nextCol}{$leyendaRow}:" . chr(ord($nextCol) + 1) . "{$leyendaRow}");
            $sheet->setCellValue("{$nextCol}{$leyendaRow}", $p['nombre'] . ' (' . substr($p['hora_inicio'], 0, 5) . '-' . substr($p['hora_fin'], 0, 5) . ')');
            $sheet->getStyle("{$nextCol}{$leyendaRow}")->getFont()->setSize(8);
            $col = chr(ord($nextCol) + 2);
            if (ord($col) > ord('Z')) break;
        }
        // Descanso
        $sheet->setCellValue("{$col}{$leyendaRow}", 'D');
        $sheet->getStyle("{$col}{$leyendaRow}")->applyFromArray([
            'font'      => ['bold' => true, 'size' => 9],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F3F4F6']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDE]]],
        ]);
        $nextCol = chr(ord($col) + 1);
        $sheet->setCellValue("{$nextCol}{$leyendaRow}", 'Descanso');
        $sheet->getStyle("{$nextCol}{$leyendaRow}")->getFont()->setSize(8);

        // ── Metadata oculta ───────────────────────────────────────────────────
        $metaCol = $this->numToCol($diasEnMes + 5);
        $sheet->setCellValue("{$metaCol}1", $unidad->id);
        $sheet->setCellValue("{$metaCol}2", $anio);
        $sheet->setCellValue("{$metaCol}3", $mes);
        $sheet->getColumnDimension($metaCol)->setVisible(false);

        // Freeze pane: fijar columna A y filas 1-4
        $sheet->freezePane('C5');
    }

    // =========================================================================
    // HOJA 2: LLENADO RAPIDO
    // =========================================================================

    private function crearHojaLlenadoRapido(
        Spreadsheet $spreadsheet,
        array $empleados,
        array $plantillas,
        object $unidad,
        int $anio,
        int $mes
    ): void {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Llenado Rapido');
        $nombreMes = $this->nombreMes($mes) . ' ' . $anio;

        // Titulo
        $sheet->mergeCells('A1:D1');
        $sheet->setCellValue('A1', "LLENADO RAPIDO  |  {$unidad->nombre}  |  {$nombreMes}");
        $sheet->getStyle('A1')->applyFromArray([
            'font'      => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::AZUL_MARCA]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);

        $sheet->mergeCells('A2:D2');
        $sheet->setCellValue('A2', 'Asigna el mismo turno a un empleado para todo el mes. Usa los codigos de la hoja "Catalogo". D = descanso.');
        $sheet->getStyle('A2')->applyFromArray([
            'font'      => ['italic' => true, 'size' => 9],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::AZUL_CLARO]],
            'alignment' => ['indent' => 1],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(15);

        // Cabecera (fila 4)
        $headerRow = 4;
        $headers = ['EMPLEADO', 'ID', 'TURNO TODO EL MES', 'OBSERVACION'];
        foreach ($headers as $hi => $hLabel) {
            $col = chr(65 + $hi);
            $sheet->setCellValue("{$col}{$headerRow}", $hLabel);
        }
        $sheet->getStyle("A{$headerRow}:D{$headerRow}")->applyFromArray([
            'font'      => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::AZUL_MARCA]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDE]]],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(22);

        $codigosValidos   = array_merge(array_column($plantillas, 'codigo'), ['D']);
        $listaValidacion  = '"' . implode(',', $codigosValidos) . '"';

        foreach ($empleados as $i => $emp) {
            $dataRow = $headerRow + 1 + $i;
            $bgRow   = ($i % 2 === 0) ? 'FFFFFF' : 'F9FAFB';

            $sheet->setCellValue("A{$dataRow}", $emp['nombre']);
            $sheet->setCellValue("B{$dataRow}", $emp['id']);
            $sheet->setCellValue("C{$dataRow}", '');
            $sheet->setCellValue("D{$dataRow}", '');

            $sheet->getStyle("A{$dataRow}:D{$dataRow}")->applyFromArray([
                'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgRow]],
                'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDE]]],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getStyle("A{$dataRow}")->getFont()->setSize(9);
            $sheet->getStyle("C{$dataRow}")->applyFromArray([
                'font'      => ['bold' => true, 'size' => 10],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
            $sheet->getRowDimension($dataRow)->setRowHeight(20);

            // Validacion dropdown turno
            $val = $sheet->getCell("C{$dataRow}")->getDataValidation();
            $val->setType(DataValidation::TYPE_LIST);
            $val->setErrorStyle(DataValidation::STYLE_WARNING);
            $val->setAllowBlank(true);
            $val->setShowDropDown(true);
            $val->setFormula1($listaValidacion);
            $val->setShowInputMessage(true);
            $val->setPromptTitle('Turno');
            $val->setPrompt(implode(', ', $codigosValidos));
        }

        $sheet->getColumnDimension('B')->setVisible(false);
        $sheet->getColumnDimension('A')->setWidth(32);
        $sheet->getColumnDimension('C')->setWidth(20);
        $sheet->getColumnDimension('D')->setWidth(30);

        // Metadata oculta
        $sheet->setCellValue('Z1', $unidad->id);
        $sheet->setCellValue('Z2', $anio);
        $sheet->setCellValue('Z3', $mes);
        $sheet->getColumnDimension('Z')->setVisible(false);
    }

    // =========================================================================
    // HOJA 3: CATALOGO DE CODIGOS
    // =========================================================================

    private function crearHojaCatalogo(Spreadsheet $spreadsheet, array $plantillas, string $unidadNombre): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Catalogo');

        // Titulo
        $sheet->mergeCells('A1:F1');
        $sheet->setCellValue('A1', 'CATALOGO DE CODIGOS DE PLANTILLA');
        $sheet->getStyle('A1')->applyFromArray([
            'font'      => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::AZUL_MARCA]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);

        $sheet->mergeCells('A2:F2');
        $sheet->setCellValue('A2', "Codigos disponibles para: {$unidadNombre}. Usa estos codigos en la hoja de carga.");
        $sheet->getStyle('A2')->applyFromArray([
            'font'  => ['italic' => true, 'size' => 9],
            'fill'  => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::AZUL_CLARO]],
            'alignment' => ['indent' => 1, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(15);

        // Cabecera (fila 4)
        $headerRow = 4;
        $cols   = ['A' => 'CODIGO', 'B' => 'NOMBRE', 'C' => 'INICIO', 'D' => 'FIN', 'E' => 'HORAS', 'F' => 'TIPO'];
        foreach ($cols as $c => $label) {
            $sheet->setCellValue("{$c}{$headerRow}", $label);
        }
        $sheet->getStyle("A{$headerRow}:F{$headerRow}")->applyFromArray([
            'font'      => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::AZUL_MARCA]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDE]]],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(22);

        // Descanso (siempre disponible)
        $row = $headerRow + 1;
        $sheet->setCellValue("A{$row}", 'D');
        $sheet->setCellValue("B{$row}", 'Descanso');
        $sheet->setCellValue("C{$row}", '---');
        $sheet->setCellValue("D{$row}", '---');
        $sheet->setCellValue("E{$row}", '0h');
        $sheet->setCellValue("F{$row}", 'Descanso');
        $sheet->getStyle("A{$row}:F{$row}")->applyFromArray([
            'font'  => ['italic' => true, 'size' => 9, 'color' => ['rgb' => '6B7280']],
            'fill'  => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F3F4F6']],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDE]]],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(18);

        // Plantillas
        foreach ($plantillas as $i => $p) {
            $row++;
            $hex   = ltrim($p['color_hex'] ?? '6366f1', '#');
            if (strlen($hex) !== 6) $hex = '6366f1';
            $bgHex = strtoupper($hex);

            // Calcula duracion
            $duracion = $this->calcularDuracion($p['hora_inicio'], $p['hora_fin']);
            if (!empty($p['hora_inicio_2']) && !empty($p['hora_fin_2'])) {
                $duracion += $this->calcularDuracion($p['hora_inicio_2'], $p['hora_fin_2']);
            }
            $tipo = ($p['es_nocturno'] ?? false) ? 'Nocturno' : 'Diurno';
            if (!empty($p['hora_inicio_2'])) $tipo .= ' partido';

            $sheet->setCellValue("A{$row}", $p['codigo']);
            $sheet->setCellValue("B{$row}", $p['nombre']);
            $sheet->setCellValue("C{$row}", substr($p['hora_inicio'] ?? '', 0, 5) . (!empty($p['hora_inicio_2']) ? ' / ' . substr($p['hora_inicio_2'], 0, 5) : ''));
            $sheet->setCellValue("D{$row}", substr($p['hora_fin'] ?? '', 0, 5) . (!empty($p['hora_fin_2']) ? ' / ' . substr($p['hora_fin_2'], 0, 5) : ''));
            $sheet->setCellValue("E{$row}", $duracion . 'h');
            $sheet->setCellValue("F{$row}", $tipo);

            // Color del codigo
            $textColor = $this->colorTextoContraste($bgHex);
            $sheet->getStyle("A{$row}")->applyFromArray([
                'font'      => ['bold' => true, 'size' => 11, 'color' => ['rgb' => $textColor]],
                'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgHex]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDE]]],
            ]);
            $bgFila = ($i % 2 === 0) ? 'FFFFFF' : 'F9FAFB';
            $sheet->getStyle("B{$row}:F{$row}")->applyFromArray([
                'font'    => ['size' => 9],
                'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgFila]],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDE]]],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getRowDimension($row)->setRowHeight(22);
        }

        // Anchos
        $sheet->getColumnDimension('A')->setWidth(10);
        $sheet->getColumnDimension('B')->setWidth(22);
        $sheet->getColumnDimension('C')->setWidth(14);
        $sheet->getColumnDimension('D')->setWidth(14);
        $sheet->getColumnDimension('E')->setWidth(8);
        $sheet->getColumnDimension('F')->setWidth(16);
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    private function obtenerEmpleados(int $idUnidad): array
    {
        try {
            $rows = DB::table('config_unidades_fun_usuarios as cfu')
                ->join('config_person_tercero as t', 't.id', '=', 'cfu.id_person')
                ->where('cfu.id_unidad_funcional', $idUnidad)
                ->select('cfu.id_person as id', 't.nombre')
                ->orderBy('t.nombre')
                ->get()
                ->map(fn($e) => ['id' => $e->id, 'nombre' => $e->nombre])
                ->toArray();
            if (!empty($rows)) return $rows;
        } catch (\Exception $e) {}

        // Fallback: empleados con asignaciones previas
        return DB::table('humtal_ct_asignacion as a')
            ->join('humtal_ct_cuadro as c', 'c.id', '=', 'a.id_cuadro')
            ->join('config_person_tercero as t', 't.id', '=', 'a.id_empleado')
            ->where('c.id_unidad_funcional', $idUnidad)
            ->select('t.id', 't.nombre')
            ->distinct()
            ->orderBy('t.nombre')
            ->get()
            ->map(fn($e) => ['id' => $e->id, 'nombre' => $e->nombre])
            ->toArray();
    }

    private function obtenerPlantillas(?int $idEmpresa): array
    {
        $query = CtPlantilla::where('estado', true);
        if ($idEmpresa) {
            $query->where(function ($q) use ($idEmpresa) {
                $q->where('id_empresa', $idEmpresa)->orWhereNull('id_empresa');
            });
        }
        return $query->orderBy('codigo')->get()->toArray();
    }

    private function obtenerFestivosMes(int $anio, int $mes): array
    {
        $inicio = sprintf('%04d-%02d-01', $anio, $mes);
        $fin    = sprintf('%04d-%02d-%02d', $anio, $mes, Carbon::create($anio, $mes, 1)->daysInMonth);
        $rows = DB::table('humtal_ct_festivos')
            ->whereBetween('fecha', [$inicio, $fin])
            ->pluck('fecha');
        $map = [];
        foreach ($rows as $f) $map[$f] = true;
        return $map;
    }

    private function calcularDuracion(string $inicio, string $fin): float
    {
        [$h1, $m1] = array_map('intval', explode(':', substr($inicio, 0, 5)));
        [$h2, $m2] = array_map('intval', explode(':', substr($fin,   0, 5)));
        $mins = ($h2 * 60 + $m2) - ($h1 * 60 + $m1);
        if ($mins < 0) $mins += 1440;
        return round($mins / 60, 1);
    }

    /**
     * Texto blanco o negro segun luminancia del fondo.
     */
    private function colorTextoContraste(string $bgHex): string
    {
        $r = hexdec(substr($bgHex, 0, 2));
        $g = hexdec(substr($bgHex, 2, 2));
        $b = hexdec(substr($bgHex, 4, 2));
        $lum = (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255;
        return $lum > 0.55 ? '1F2937' : 'FFFFFF';
    }

    private function nombreMes(int $mes): string
    {
        return ['', 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio',
                'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'][$mes];
    }

    /**
     * Convierte numero de columna (0-indexed) a letra Excel.
     * 0=A, 1=B, 2=C, ..., 25=Z, 26=AA, etc.
     * Se llama con ($d + 1) donde $d empieza en 1, por lo que dia1 -> numToCol(2) -> C.
     */
    private function numToCol(int $num): string
    {
        $col = '';
        while ($num >= 0) {
            $col = chr(65 + ($num % 26)) . $col;
            $num = intdiv($num, 26) - 1;
        }
        return $col;
    }
}
