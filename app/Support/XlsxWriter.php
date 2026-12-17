<?php

namespace App\Support;

use DateTimeInterface;
use RuntimeException;
use ZipArchive;

/**
 * Escritor mínimo de libros Excel (.xlsx, Office Open XML) sin dependencias externas.
 *
 * Cada hoja lleva encabezado con estilo, fila de títulos fija, filtros automáticos y
 * anchos de columna. Los números se guardan como números (para que Excel pueda sumar y
 * filtrar por rango) y las fechas como fechas reales de Excel.
 */
class XlsxWriter
{
    public const TEXTO = 'texto';
    public const ENTERO = 'entero';
    public const PESOS = 'pesos';
    public const DECIMAL = 'decimal';
    public const FECHA = 'fecha';
    public const FECHA_HORA = 'fecha_hora';

    /** Índice del estilo (cellXfs) para cada tipo de columna. */
    private const ESTILO = [self::TEXTO => 0, self::ENTERO => 2, self::PESOS => 3, self::DECIMAL => 4, self::FECHA => 5, self::FECHA_HORA => 6];

    /** @var array<int, array{nombre: string, columnas: array, filas: iterable}> */
    private array $hojas = [];

    /**
     * @param  array<int, array{titulo: string, tipo: string, ancho?: float}>  $columnas
     * @param  iterable<array<int, mixed>>  $filas  valores en el mismo orden que las columnas
     */
    public function agregarHoja(string $nombre, array $columnas, iterable $filas): self
    {
        $this->hojas[] = ['nombre' => mb_substr($nombre, 0, 31), 'columnas' => array_values($columnas), 'filas' => $filas];

        return $this;
    }

    /** Escribe el libro en un archivo temporal y devuelve su ruta. */
    public function guardar(): string
    {
        if ($this->hojas === []) {
            throw new RuntimeException('El libro no tiene hojas.');
        }
        $ruta = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive;
        if ($zip->open($ruta, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el archivo Excel.');
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypes());
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml', $this->workbook());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRels());
        $zip->addFromString('xl/styles.xml', $this->estilos());
        foreach ($this->hojas as $i => $hoja) {
            $zip->addFromString('xl/worksheets/sheet'.($i + 1).'.xml', $this->hoja($hoja));
        }
        $zip->close();

        return $ruta;
    }

    /** Letra de columna Excel para un índice base 0 (0 → A, 26 → AA). */
    public static function columna(int $indice): string
    {
        $letra = '';
        for ($n = $indice + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letra = chr(65 + ($n - 1) % 26).$letra;
        }

        return $letra;
    }

    /** Número de serie de fecha de Excel (días desde 1899-12-30), con fracción para la hora. */
    public static function serialFecha(DateTimeInterface $fecha): float
    {
        $base = new \DateTimeImmutable('1899-12-30 00:00:00', $fecha->getTimezone());
        $local = \DateTimeImmutable::createFromInterface($fecha);
        $dias = (int) $base->diff($local->setTime(0, 0))->format('%a');
        $segundos = ((int) $local->format('H')) * 3600 + ((int) $local->format('i')) * 60 + (int) $local->format('s');

        return $dias + $segundos / 86400;
    }

    private static function esc(string $texto): string
    {
        // Quita caracteres de control no permitidos en XML
        $texto = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $texto) ?? '';

        return htmlspecialchars($texto, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function hoja(array $hoja): string
    {
        $columnas = $hoja['columnas'];
        $ultima = self::columna(count($columnas) - 1);

        $filasXml = '<row r="1">';
        foreach ($columnas as $c => $col) {
            $filasXml .= '<c r="'.self::columna($c).'1" t="inlineStr" s="1"><is><t>'.self::esc($col['titulo']).'</t></is></c>';
        }
        $filasXml .= '</row>';

        $r = 1;
        foreach ($hoja['filas'] as $fila) {
            $r++;
            $filasXml .= '<row r="'.$r.'">';
            foreach (array_values($fila) as $c => $valor) {
                if ($valor === null || $valor === '') {
                    continue;
                }
                $ref = self::columna($c).$r;
                $tipo = $columnas[$c]['tipo'] ?? self::TEXTO;
                if ($valor instanceof DateTimeInterface) {
                    $filasXml .= '<c r="'.$ref.'" s="'.self::ESTILO[$tipo === self::FECHA_HORA ? self::FECHA_HORA : self::FECHA].'"><v>'.self::serialFecha($valor).'</v></c>';
                } elseif ($tipo !== self::TEXTO && is_numeric($valor)) {
                    $filasXml .= '<c r="'.$ref.'" s="'.self::ESTILO[$tipo].'"><v>'.(0 + $valor).'</v></c>';
                } else {
                    $filasXml .= '<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'.self::esc((string) $valor).'</t></is></c>';
                }
            }
            $filasXml .= '</row>';
        }
        $rango = 'A1:'.$ultima.max($r, 2);

        $cols = '<cols>';
        foreach ($columnas as $c => $col) {
            $ancho = $col['ancho'] ?? max(10, min(45, mb_strlen($col['titulo']) + 3));
            $cols .= '<col min="'.($c + 1).'" max="'.($c + 1).'" width="'.$ancho.'" customWidth="1"/>';
        }
        $cols .= '</cols>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<dimension ref="'.$rango.'"/>'
            .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="A2" sqref="A2"/></sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="15"/>'
            .$cols
            .'<sheetData>'.$filasXml.'</sheetData>'
            .'<autoFilter ref="'.$rango.'"/>'
            .'</worksheet>';
    }

    private function contentTypes(): string
    {
        $hojas = '';
        foreach ($this->hojas as $i => $_) {
            $hojas .= '<Override PartName="/xl/worksheets/sheet'.($i + 1).'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .$hojas.'</Types>';
    }

    private function workbook(): string
    {
        $hojas = ''; $nombres = '';
        foreach ($this->hojas as $i => $hoja) {
            $hojas .= '<sheet name="'.self::esc($hoja['nombre']).'" sheetId="'.($i + 1).'" r:id="rId'.($i + 1).'"/>';
        }
        // Rango del filtro de cada hoja (Excel lo registra como nombre oculto)
        foreach ($this->hojas as $i => $hoja) {
            $n = 1 + (is_countable($hoja['filas']) ? count($hoja['filas']) : 0);
            $nombres .= '<definedName name="_xlnm._FilterDatabase" localSheetId="'.$i.'" hidden="1">\''
                .str_replace("'", "''", self::esc($hoja['nombre'])).'\'!$A$1:$'.self::columna(count($hoja['columnas']) - 1).'$'.max($n, 2).'</definedName>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<bookViews><workbookView/></bookViews>'
            .'<sheets>'.$hojas.'</sheets>'
            .'<definedNames>'.$nombres.'</definedNames>'
            .'</workbook>';
    }

    private function workbookRels(): string
    {
        $rels = '';
        foreach ($this->hojas as $i => $_) {
            $rels .= '<Relationship Id="rId'.($i + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.($i + 1).'.xml"/>';
        }
        $rels .= '<Relationship Id="rId'.(count($this->hojas) + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels.'</Relationships>';
    }

    private function estilos(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="4">'
            .'<numFmt numFmtId="164" formatCode="&quot;$&quot;#,##0"/>'
            .'<numFmt numFmtId="165" formatCode="dd\-mm\-yyyy"/>'
            .'<numFmt numFmtId="166" formatCode="#,##0.0"/>'
            .'<numFmt numFmtId="167" formatCode="dd\-mm\-yyyy\ hh:mm"/>'
            .'</numFmts>'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF1F4E79"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="7">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment wrapText="1" vertical="center"/></xf>'
            .'<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="166" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="167" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }
}
