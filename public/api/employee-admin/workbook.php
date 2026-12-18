<?php

declare(strict_types=1);

const EMPLOYEE_WORKBOOK_LIMIT = 262144;
const EMPLOYEE_XLSX_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
const EMPLOYEE_XLSX_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
const EMPLOYEE_PACKAGE_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

function withEmployeeWorkbook(?string $bytes, callable $action): mixed
{
    if (!class_exists(PharData::class) || !function_exists('simplexml_load_string')) {
        throw new ApiError('Excel upload and download require PHP Phar and SimpleXML support.', 503);
    }
    $reservation = tempnam(sys_get_temp_dir(), 'rbp-xlsx-');
    if ($reservation === false) {
        throw new RuntimeException('Could not create workbook storage.');
    }
    $path = $reservation . '.zip';
    try {
        if ($bytes !== null && file_put_contents($path, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Could not store uploaded workbook.');
        }
        try {
            $archive = new PharData($path, 0, null, Phar::ZIP);
        } catch (UnexpectedValueException $error) {
            if ($bytes === null) {
                throw $error;
            }
            throw new ApiError('Choose a valid Excel .xlsx workbook.', 422);
        }
        if ($bytes !== null) {
            return $action($archive);
        }
        $archive->startBuffering();
        $action($archive);
        $archive->stopBuffering();
        if (($template = file_get_contents($path)) === false) {
            throw new RuntimeException('Could not generate the workbook template.');
        }
        return $template;
    } finally {
        unset($archive);
        if (is_file($path)) {
            unlink($path);
        }
        unlink($reservation);
    }
}

function employeeCatalogWorkbookSheets(): array
{
    $sheets = [];
    $catalogs = employeeCatalogs();
    foreach (employeeCatalogSheets() as $key => $name) {
        $sheets[$key] = ['name' => $name, 'fields' => ['code' => $catalogs[$key]['codeLimit'],
            'name' => $catalogs[$key]['nameLimit']], 'unique' => ['code'], 'uniqueLabel' => 'Code'];
    }
    return $sheets;
}

function employeeMovementWorkbookSheets(): array
{
    $movementFields = ['identityId' => 20];
    foreach (employeeMovementCodes() as $field => [, , $limit]) {
        $movementFields[$field] = $limit;
    }
    $movementFields['dateEffective'] = 10;
    return [
        'identity' => ['name' => 'Employee Identities', 'fields' => employeeIdentityFields(),
            'unique' => ['identityId'], 'uniqueLabel' => 'Identity ID'],
        'movement' => ['name' => 'Employee Movement', 'fields' => $movementFields,
            'unique' => ['identityId', 'dateEffective'], 'uniqueLabel' => 'Identity ID and effective date'],
    ];
}

function employeeWorkbookTemplate(array $definitions): string
{
    return withEmployeeWorkbook(null, static function (PharData $zip) use ($definitions): void {
        $main = EMPLOYEE_XLSX_NS;
        $rel = EMPLOYEE_XLSX_REL;
        $package = EMPLOYEE_PACKAGE_REL;
        $contentTypes = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>';
        $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
        $sheets = '';
        $relationships = '';
        $id = 0;
        foreach ($definitions as ['name' => $sheet, 'fields' => $fields]) {
            ++$id;
            $sheets .= "<sheet name=\"$sheet\" sheetId=\"$id\" r:id=\"rId$id\"/>";
            $relationships .= "<Relationship Id=\"rId$id\" Type=\"$rel/worksheet\" Target=\"worksheets/sheet$id.xml\"/>";
            $contentTypes .= "<Override PartName=\"/xl/worksheets/sheet$id.xml\" ContentType=\"$type.worksheet+xml\"/>";
            $headers = '';
            foreach (array_keys($fields) as $offset => $field) {
                $column = chr(65 + $offset);
                $headers .= "<c r=\"{$column}1\" t=\"inlineStr\"><is><t>$field</t></is></c>";
            }
            $width = count($fields);
            $zip->addFromString("xl/worksheets/sheet$id.xml", "<worksheet xmlns=\"$main\">"
                . "<cols><col min=\"1\" max=\"$width\" width=\"24\" style=\"1\" customWidth=\"1\"/></cols>"
                . "<sheetData><row r=\"1\">$headers</row></sheetData></worksheet>");
        }
        $zip->addFromString('_rels/.rels', "<Relationships xmlns=\"$package\">"
            . "<Relationship Id=\"rId1\" Type=\"$rel/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>");
        $zip->addFromString('xl/workbook.xml', "<workbook xmlns=\"$main\" xmlns:r=\"$rel\"><sheets>$sheets</sheets></workbook>");
        $zip->addFromString('xl/_rels/workbook.xml.rels', "<Relationships xmlns=\"$package\">$relationships"
            . "<Relationship Id=\"rIdStyles\" Type=\"$rel/styles\" Target=\"styles.xml\"/></Relationships>");
        $zip->addFromString('xl/styles.xml', "<styleSheet xmlns=\"$main\">"
            . '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
        $zip->addFromString('[Content_Types].xml', $contentTypes
            . "<Override PartName=\"/xl/workbook.xml\" ContentType=\"$type.sheet.main+xml\"/>"
            . "<Override PartName=\"/xl/styles.xml\" ContentType=\"$type.styles+xml\"/></Types>");
    });
}

function downloadEmployeeWorkbook(array $definitions, string $filename): never
{
    $template = employeeWorkbookTemplate($definitions);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo $template;
    exit;
}

function employeeWorkbookXml(PharData $zip, string $part, string $label): SimpleXMLElement
{
    if (!isset($zip[$part]) || !$zip[$part]->isFile() || $zip[$part]->getSize() > 2 * 1024 * 1024) {
        throw new ApiError("$label is missing or too large.", 422);
    }
    try {
        $xml = $zip[$part]->getContent();
    } catch (RuntimeException) {
        throw new ApiError("$label contains invalid Excel data.", 422);
    }
    // Require UTF-8 XML and exclude DTDs before handing input to the parser.
    if ($xml === false || str_contains($xml, "\0") || preg_match('//u', $xml) !== 1 || stripos($xml, '<!DOCTYPE') !== false
        || (preg_match('/^(?:\xEF\xBB\xBF)?<\?xml\s+[^?]*\bencoding\s*=\s*(["\'])([^"\']+)\1/i', $xml, $encoding)
            && strcasecmp($encoding[2], 'UTF-8') !== 0)
        || ($parsed = @simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET)) === false) {
        throw new ApiError("$label contains invalid Excel data.", 422);
    }
    return $parsed;
}

function employeeWorkbookText(SimpleXMLElement $string): string
{
    $value = (string) $string->t;
    foreach ($string->r as $run) {
        $value .= (string) $run->t;
    }
    return $value;
}

function readEmployeeWorkbook(mixed $encoded, array $definitions): array
{
    if (!is_string($encoded) || strlen($encoded) > 4 * ceil(EMPLOYEE_WORKBOOK_LIMIT / 3)
        || ($bytes = base64_decode($encoded, true)) === false || strlen($bytes) > EMPLOYEE_WORKBOOK_LIMIT) {
        throw new ApiError('Choose an Excel .xlsx workbook up to 256 KB.', 422);
    }
    if (!str_starts_with($bytes, "PK\x03\x04")) {
        throw new ApiError('Choose a valid Excel .xlsx workbook.', 422);
    }
    return withEmployeeWorkbook($bytes, static function (PharData $zip) use ($definitions): array {
        $book = employeeWorkbookXml($zip, 'xl/workbook.xml', 'Workbook');
        $rels = employeeWorkbookXml($zip, 'xl/_rels/workbook.xml.rels', 'Workbook sheet index');
        $paths = [];
        foreach ($rels->Relationship as $rel) {
            $target = (string) $rel['Target'];
            if ((string) $rel['Type'] === EMPLOYEE_XLSX_REL . '/worksheet' && (string) $rel['TargetMode'] !== 'External'
                && preg_match('~^(?:/xl/)?(worksheets/[a-zA-Z0-9_.-]+\.xml)$~D', $target, $parts)) {
                $paths[(string) $rel['Id']] = 'xl/' . $parts[1];
            }
        }
        $sheets = array_flip(array_map(static fn (array $definition): string => $definition['name'], $definitions));
        $strings = [];
        if (isset($zip['xl/sharedStrings.xml'])) {
            foreach (employeeWorkbookXml($zip, 'xl/sharedStrings.xml', 'Workbook text table')->si as $string) {
                $strings[] = employeeWorkbookText($string);
            }
        }
        $groups = [];
        $seen = [];
        $count = 0;
        foreach ($book->sheets->sheet as $entry) {
            $sheet = (string) $entry['name'];
            $key = $sheets[$sheet] ?? null;
            $id = (string) $entry->attributes(EMPLOYEE_XLSX_REL)['id'];
            if ($key === null || isset($seen[$sheet]) || !isset($paths[$id])) {
                throw new ApiError("Unexpected, duplicate, or invalid sheet '$sheet'. Use the sheets in the template.", 422);
            }
            $seen[$sheet] = true;
            $xml = employeeWorkbookXml($zip, $paths[$id], "Sheet '$sheet'");
            $previous = 0;
            $firstRows = [];
            $definition = $definitions[$key];
            $fields = $definition['fields'];
            $headers = array_keys($fields);
            $headerError = "$sheet, row 1: Use the headers from the template.";
            foreach ($xml->sheetData->row as $row) {
                $number = filter_var((string) $row['r'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1048576]]);
                if ($number === false || $number <= $previous) {
                    throw new ApiError("$sheet contains invalid Excel row numbers.", 422);
                }
                if ($previous === 0 && $number !== 1) {
                    throw new ApiError($headerError, 422);
                }
                $previous = $number;
                $where = "$sheet, row $number";
                $values = readEmployeeWorkbookRow($row, $number, $where, $strings, $headers);
                if ($number === 1) {
                    if (array_values($values) !== $headers) {
                        throw new ApiError($headerError, 422);
                    }
                } elseif (array_filter($values, static fn (string $value): bool => $value !== '') !== []) {
                    foreach ($values as $field => $value) {
                        $limit = $fields[$field];
                        if (preg_match('/^[^\x00-\x1f\x7f]{1,' . $limit . '}$/uD', $value) !== 1) {
                            throw new ApiError("$where: Enter a valid $field (up to $limit characters).", 422);
                        }
                    }
                    $parts = array_map(static fn (string $field): string => $values[$field], $definition['unique']);
                    $unique = strtolower(implode(' / ', $parts));
                    if (isset($firstRows[$unique])) {
                        $label = $definition['uniqueLabel'];
                        $value = implode(' / ', $parts);
                        throw new ApiError("$where: $label '$value' also appears on row $firstRows[$unique].", 422);
                    }
                    $firstRows[$unique] = $number;
                    if (++$count > 500) {
                        throw new ApiError("$where: Use at most 500 data rows across the workbook.", 422);
                    }
                    $groups[$key][$number] = $values;
                }
            }
            if ($previous === 0) {
                throw new ApiError($headerError, 422);
            }
        }
        if ($missing = array_diff_key($sheets, $seen)) {
            throw new ApiError('Missing sheets: ' . implode(', ', array_keys($missing)) . '.', 422);
        }
        if (!$groups) {
            throw new ApiError('Enter at least one data row in the workbook.', 422);
        }
        return $groups;
    });
}

function readEmployeeWorkbookRow(SimpleXMLElement $row, int $number, string $where, array $strings, array $headers): array
{
    $values = array_fill_keys($headers, '');
    $fields = [];
    foreach ($headers as $offset => $field) {
        $fields[chr(65 + $offset) . $number] = $field;
    }
    $seen = [];
    foreach ($row->c as $cell) {
        $ref = (string) $cell['r'];
        $type = (string) $cell['t'];
        $value = (string) $cell->v;
        if (isset($cell->f) || in_array($type, ['e', 'b', 'd'], true)) {
            throw new ApiError("$where: Use text or numbers for codes and names.", 422);
        }
        if ($type === 's') {
            if (!ctype_digit($value) || !isset($strings[(int) $value])) {
                throw new ApiError("$where: A cell contains invalid Excel text.", 422);
            }
            $value = $strings[(int) $value];
        } elseif ($type === 'inlineStr') {
            $value = isset($cell->is) ? employeeWorkbookText($cell->is) : '';
        }
        $field = $fields[$ref] ?? null;
        if ($field === null) {
            if (trim($value) !== '') {
                throw new ApiError("$where: Use only the columns in the template.", 422);
            }
            continue;
        }
        if (isset($seen[$field])) {
            throw new ApiError("$where: A cell is listed more than once.", 422);
        }
        $seen[$field] = true;
        $values[$field] = trim($value);
    }
    return $values;
}
