# Import and edit a catalogue

Relais turns a local CSV, XLS or XLSX file into an editable sheet. Opening a file, changing cells and exporting a selection do not contact the ERP. The browser asks for confirmation before submitting a batch.

![Editable sample sheet with a negative stock quantity and a price that needs review](images/import.png)

## Try the supplied files

1. Open [catalogue.csv](../examples/catalogue.csv). The first product, `NOM-001`, costs €89.90 before tax and has 12 units in stock. The free-form `Emplacement` column stays in the grid and in exports, outside the ERP message.
2. Double-click to edit a cell. Click a single cell and paste a range from Excel to fill multiple cells. Pasting while the text editor is open keeps all lines in one cell. Use Ctrl+Z and Ctrl+Y to undo or redo edits.
3. Use **Exporter** to download the whole grid, a filtered result in its current order or the selected rows. Reopen the result to verify the change.
4. Open [catalogue.xlsx](../examples/catalogue.xlsx). **Catalogue** contains the same twelve products. **À corriger** has five rows, four with errors. Enter a price for the placeholder, fix the negative stock, give the second calendar product a distinct SKU such as `CAL-002` and fill in the name of `OSL-001`.

**Envoyer à l’ERP** submits the checked rows. When no rows are checked, the preview includes the entire sheet, even rows hidden by a filter. A product omitted from an import stays in the ERP.

## How the suggested mapping works

[ColumnIndex](../src/Import/ColumnIndex.php) normalizes headings and records all positions for each name. [ColumnMatcher](../src/Import/ColumnMatcher.php) uses ordered French and English aliases for SKU, name, category, price and stock.

For example, `Prix HT` takes precedence over `Prix`. If the file contains `SKU`, `Prix`, `Prix HT` and `Prix H.T. (€)`, the last two headings tie. Relais reports columns 3 and 4 and leaves the price unmapped. Pick one in **Associer les colonnes**. This happens before the editor renames duplicate headings.

Prices are in euros before tax. A non-euro currency symbol or a tax-inclusive heading needs manual review. Relais does not convert currencies. When category is unmapped, the preview preserves the current ERP category. [Version checks](architecture.md) stop a stale preview from overwriting a more recent change.

## Parsing and export rules

- **Delimited text.** [CsvText](../src/Import/CsvText.php) accepts UTF-8 and reads UTF-16 or UTF-32 with a byte order mark. It reports a Windows-1252 fallback when a file without a BOM fails UTF-8 validation. [CsvDelimiter](../src/Import/CsvDelimiter.php) honours a leading Excel `sep=` directive or a quoted first heading before sampling up to 24 nonblank records. The candidates are semicolon, comma, tab and vertical bar.
- **Workbooks.** [ImportSource](../src/Import/ImportSource.php) checks size and signature. [XlsxInspector](../src/Import/XlsxInspector.php) checks archive entries and XML before PhpSpreadsheet reads the selected sheet. Password-protected workbooks and XLSM files are unsupported. Store long identifiers and leading zeroes as text in the source workbook. Excel dates can appear as serial numbers.
- **Shape.** The first nonblank row supplies headings. [TableBuilder](../src/Import/TableBuilder.php) skips empty rows and pads short ones. [ColumnTitles](../src/Import/ColumnTitles.php) generates missing headings without displacing an existing title. An export must be rectangular.
- **Formulas.** Relais reads the cell contents without calculating formulas. [XLSX exports](../src/Import/ExcelExporter.php) contain one new sheet with explicit text cells. [CSV exports](../src/Import/CsvExporter.php) use UTF-8 with a BOM, semicolons and CRLF. A leading tab protects formula-like fields. If the prefix would exceed the cell limit, export as XLSX.
- **Drafts.** [IndexedDB](../public/assets/draft.js) keeps the active sheet in this browser, scoped to the origin and port. A stale tab cannot overwrite a newer revision. Export unsaved changes before replacing a sheet or reloading a conflicting tab. Reopen the source workbook to access its other sheets.

| Limit | Value |
| --- | ---: |
| Incoming file | 5 MiB |
| Data rows × columns | 3,000 × 60 |
| Uncompressed UTF-8 cell text and headings | 8 MiB |
| Characters per cell | 32,767 |
| XLSX entries / expanded archive size | 512 / 24 MiB |
| Cells visited on the selected sheet | 180,060 |

A larger export can still be downloaded. Split it before reimporting if it exceeds 5 MiB. Formatting, charts, merged cells and macros are outside the round-trip contract.

[Import tests](../tests/Import) · [Grid tests](../tests/grid) · [Back to Relais](../README.md)
