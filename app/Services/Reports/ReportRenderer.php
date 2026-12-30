<?php

namespace App\Services\Reports;

class ReportRenderer
{
    public function renderHtml(array $report, array $parameterValues, array $queryResults, bool $preview = false): string
    {
        $page = $report['page_setup'] ?? [];
        $layout = $report['layout_json'] ?? [];
        $bands = $layout['bands'] ?? [];
        $queries = $report['queries_json'] ?? [];
        $firstQuery = $queries[0]['name'] ?? array_key_first($queryResults);
        $rows = $firstQuery ? ($queryResults[$firstQuery] ?? []) : [];
        if (empty($rows)) {
            $rows = [[]];
        }

        $size = strtolower((string) ($page['size'] ?? 'a4'));
        $letter = in_array($size, ['letter', 'carta'], true);
        $landscape = (($page['orientation'] ?? 'portrait') === 'landscape');
        $width = $landscape ? ($letter ? 1056 : 1123) : ($letter ? 816 : 794);
        $height = $landscape ? ($letter ? 816 : 794) : ($letter ? 1056 : 1123);
        $marginTop = (int) ($page['marginTop'] ?? 20);
        $marginRight = (int) ($page['marginRight'] ?? 20);
        $marginBottom = (int) ($page['marginBottom'] ?? 20);
        $marginLeft = (int) ($page['marginLeft'] ?? 20);
        $name = htmlspecialchars((string) ($report['name'] ?? 'Reporte'), ENT_QUOTES, 'UTF-8');
        $pageMinHeight = $preview ? 'min-height:' . $height . 'px;' : '';

        $html = '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>' . $name . '</title>';
        $html .= '<style>
            @page { margin: 0; }
            body { font-family: Arial, Helvetica, sans-serif; margin: 0; color: #111; }
            .page { width: ' . $width . 'px; ' . $pageMinHeight . ' margin: 0 auto; background: #fff; padding: ' . $marginTop . 'px ' . $marginRight . 'px ' . $marginBottom . 'px ' . $marginLeft . 'px; box-sizing: border-box; }
            .band { position: relative; width: 100%; overflow: hidden; }
            .band.has-table { overflow: visible; height: auto !important; }
            .el { position: absolute; box-sizing: border-box; overflow: hidden; }
            .line { border: 0; }
            table.report-table { width: 100%; border-collapse: collapse; font-size: 10px; }
            table.report-table th, table.report-table td { border: 1px solid #333; padding: 3px 4px; }
            table.report-table th { background: #eef3f8; }
        </style></head><body><div class="page">';

        $html .= $this->renderBand($bands['pageHeader'] ?? [], $parameterValues, $rows[0] ?? [], $queryResults);
        $html .= $this->renderBand($bands['reportHeader'] ?? [], $parameterValues, $rows[0] ?? [], $queryResults);

        foreach ($rows as $row) {
            $html .= $this->renderBand($bands['detail'] ?? [], $parameterValues, $row, $queryResults);
        }

        $html .= $this->renderBand($bands['reportFooter'] ?? [], $parameterValues, $rows[0] ?? [], $queryResults);
        $html .= $this->renderBand($bands['pageFooter'] ?? [], $parameterValues, $rows[0] ?? [], $queryResults);
        $html .= '</div></body></html>';

        return $html;
    }

    private function renderBand(array $band, array $parameters, array $row, array $queryResults = []): string
    {
        $height = (int) ($band['height'] ?? 40);
        $elements = $band['elements'] ?? [];
        $background = htmlspecialchars((string) ($band['backgroundColor'] ?? 'transparent'), ENT_QUOTES, 'UTF-8');
        $hasTable = false;
        foreach ($elements as $element) {
            if (($element['type'] ?? '') === 'table') {
                $hasTable = true;
                break;
            }
        }
        $class = $hasTable ? 'band has-table' : 'band';
        $html = '<div class="' . $class . '" style="height:' . $height . 'px;min-height:' . $height . 'px;background:' . $background . ';">';

        foreach ($elements as $element) {
            $html .= $this->renderElement($element, $parameters, $row, $queryResults);
        }

        $html .= '</div>';

        return $html;
    }

    private function renderElement(array $element, array $parameters, array $row, array $queryResults): string
    {
        $type = (string) ($element['type'] ?? 'label');
        $style = $this->elementStyle($element);
        $value = $this->formatValue($element, $this->resolveValue($element, $parameters, $row));

        return match ($type) {
            'line' => '<div class="el line" style="' . $style . 'border-top:' . ((int) ($element['borderWidth'] ?? 1)) . 'px solid ' . htmlspecialchars((string) ($element['borderColor'] ?? '#000'), ENT_QUOTES, 'UTF-8') . ';"></div>',
            'rectangle' => '<div class="el" style="' . $style . '"></div>',
            'checkbox' => '<div class="el" style="' . $style . '">' . ($this->isChecked($value) ? '☑' : '☐') . ' ' . htmlspecialchars((string) ($element['text'] ?? ''), ENT_QUOTES, 'UTF-8') . '</div>',
            'image' => $this->renderImage($element, $style, $value),
            'table' => $this->renderTable($element, $style, $queryResults),
            default => '<div class="el" style="' . $style . '">' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '</div>',
        };
    }

    private function renderImage(array $element, string $style, string $value): string
    {
        $src = (string) ($element['src'] ?? $value);
        if ($src === '') {
            return '<div class="el" style="' . $style . '"></div>';
        }

        return '<div class="el" style="' . $style . '"><img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" style="width:100%;height:100%;object-fit:contain;" /></div>';
    }

    private function renderTable(array $element, string $style, array $queryResults): string
    {
        $queryName = (string) ($element['query'] ?? array_key_first($queryResults) ?? '');
        $rows = $queryResults[$queryName] ?? [];
        $columns = $element['columns'] ?? [];
        if (empty($columns) && !empty($rows[0]) && is_array($rows[0])) {
            $columns = array_keys($rows[0]);
        }

        $html = '<div class="el" style="' . $style . '"><table class="report-table"><thead><tr>';
        foreach ($columns as $column) {
            $html .= '<th>' . htmlspecialchars((string) $column, ENT_QUOTES, 'UTF-8') . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($columns as $column) {
                $html .= '<td>' . htmlspecialchars((string) ($row[$column] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table></div>';

        return $html;
    }

    private function resolveValue(array $element, array $parameters, array $row): string
    {
        $type = (string) ($element['type'] ?? 'label');
        if (!empty($element['field'])) {
            return (string) ($row[$element['field']] ?? '');
        }
        if (!empty($element['parameter'])) {
            return (string) ($parameters[$element['parameter']] ?? '');
        }
        if (in_array($type, ['label', 'text', 'checkbox'], true)) {
            return (string) ($element['text'] ?? '');
        }

        return (string) ($element['text'] ?? '');
    }

    private function formatValue(array $element, string $value): string
    {
        if ($value === '') {
            return $value;
        }

        $type = (string) ($element['type'] ?? 'label');
        $format = (string) ($element['format'] ?? '');

        if (($type === 'number' || str_contains($format, '0')) && is_numeric($value)) {
            $decimals = 0;
            if (preg_match('/\.(0+)/', $format, $matches)) {
                $decimals = strlen($matches[1]);
            } elseif ($type === 'number' && $format === '') {
                $decimals = 2;
            }

            return number_format((float) $value, $decimals, ',', '.');
        }

        if ($type === 'date' || preg_match('/[dmyY]/', $format)) {
            $timestamp = strtotime($value);
            if ($timestamp) {
                return date($format !== '' ? $format : 'd/m/Y', $timestamp);
            }
        }

        return $value;
    }

    private function isChecked(string $value): bool
    {
        return in_array(strtolower($value), ['1', 'true', 'si', 'sí', 'x', 'yes'], true);
    }

    private function elementStyle(array $element): string
    {
        $parts = [
            'left:' . (int) ($element['x'] ?? 0) . 'px',
            'top:' . (int) ($element['y'] ?? 0) . 'px',
            'width:' . (int) ($element['width'] ?? 80) . 'px',
            'height:' . (int) ($element['height'] ?? 20) . 'px',
            'font-family:' . htmlspecialchars((string) ($element['fontFamily'] ?? 'Arial'), ENT_QUOTES, 'UTF-8'),
            'font-size:' . (int) ($element['fontSize'] ?? 11) . 'px',
            'font-weight:' . htmlspecialchars((string) ($element['fontWeight'] ?? 'normal'), ENT_QUOTES, 'UTF-8'),
            'font-style:' . htmlspecialchars((string) ($element['fontStyle'] ?? 'normal'), ENT_QUOTES, 'UTF-8'),
            'color:' . htmlspecialchars((string) ($element['color'] ?? '#000000'), ENT_QUOTES, 'UTF-8'),
            'text-align:' . htmlspecialchars((string) ($element['textAlign'] ?? 'left'), ENT_QUOTES, 'UTF-8'),
            'text-decoration:' . htmlspecialchars((string) ($element['textDecoration'] ?? 'none'), ENT_QUOTES, 'UTF-8'),
            'background:' . htmlspecialchars((string) ($element['backgroundColor'] ?? 'transparent'), ENT_QUOTES, 'UTF-8'),
            'padding:' . (int) ($element['padding'] ?? 1) . 'px',
        ];

        $borderWidth = (int) ($element['borderWidth'] ?? 0);
        if ($borderWidth > 0 && ($element['type'] ?? '') !== 'line') {
            $parts[] = 'border:' . $borderWidth . 'px solid ' . htmlspecialchars((string) ($element['borderColor'] ?? '#000000'), ENT_QUOTES, 'UTF-8');
        }

        return implode(';', $parts) . ';';
    }
}
