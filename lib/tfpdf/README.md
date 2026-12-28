# tFPDF 1.34

Writes PDF files with Unicode text, without LibreOffice. Used by `src/Pdf/PdfTable.php`.

- Source: https://github.com/Setasign/tFPDF (tag v1.34), LGPL 2.1 (`LICENSE.txt`), based on FPDF.
- Fonts: DejaVu Sans Condensed, free licence (`font/unifont/DejaVu_LICENSE.txt`).
- Changed for this plugin: only the needed files and two fonts are included, and `tfpdf.php` never writes a font cache into its own folder (two conditions marked "changed for SchoolAdministration").
