<?php

namespace App\Services\Workforce;

/**
 * PDF A4 de registro horario para firma: solo horas validadas + datos del empleado.
 * No incluye planificado, fichado original ni computable de nómina.
 */
class PunchTimesheetPdf extends \FPDF
{
    /** @var array<string, mixed> */
    private array $meta;

    /** @var list<array<string, mixed>> */
    private array $days;

    private bool $provisional;

    /** Anchos de columna (mm) — Fecha | Entrada | Salida | Descanso | Total */
    private const COLS = [28, 38, 38, 36, 42];

    private const BOX_GAP = 6.0;

    private const BOX_RADIUS = 1.8;

    private const PETROL = [34, 77, 95];

    private const BORDER = [200, 208, 214];

    /**
     * @param  array{
     *   company: string,
     *   company_cif: string,
     *   store: string,
     *   employee: string,
     *   dni: string,
     *   social_security: string,
     *   period: string,
     *   issued_at: string
     * }  $meta
     * @param  list<array<string, mixed>>  $days
     */
    public function __construct(array $meta, array $days, bool $provisional = false)
    {
        parent::__construct('P', 'mm', 'A4');
        $this->meta = $meta;
        $this->days = $days;
        $this->provisional = $provisional;
        // Sin compresión: PDFs cortos y texto auditable en tests / inspección.
        $this->SetCompression(false);
        $this->SetAutoPageBreak(true, 28);
        $this->SetMargins(12, 12, 12);
        $this->AliasNbPages();
    }

    public function Header(): void
    {
        $this->SetFont('Helvetica', 'B', 14);
        $this->SetTextColor(...self::PETROL);
        $this->Cell(0, 7, $this->txt('Fintrax · Registro horario'), 0, 1, 'L');
        $this->Ln(2);

        $usable = $this->GetPageWidth() - $this->lMargin - $this->rMargin;
        $boxW = ($usable - self::BOX_GAP) / 2;
        $boxH = 28.0;
        $x0 = $this->lMargin;
        $y0 = $this->GetY();

        $this->drawInfoBox($x0, $y0, $boxW, $boxH, 'DATOS DE LA EMPRESA', [
            ['Empresa', (string) ($this->meta['company'] ?? 'No informado')],
            ['CIF/NIF', (string) ($this->meta['company_cif'] ?? 'No informado')],
            ['Establecimiento', (string) (($this->meta['store'] ?? '') !== '' ? $this->meta['store'] : 'No informado')],
        ]);

        $this->drawInfoBox($x0 + $boxW + self::BOX_GAP, $y0, $boxW, $boxH, 'DATOS DEL EMPLEADO', [
            ['Nombre', (string) ($this->meta['employee'] ?? 'No informado')],
            ['DNI/NIE', (string) ($this->meta['dni'] ?? 'No informado')],
            ['N.º Seguridad Social', (string) ($this->meta['social_security'] ?? 'No informado')],
        ]);

        $this->SetY($y0 + $boxH + 4);

        // Período completo en negrita (también en páginas siguientes).
        $this->SetFont('Helvetica', 'B', 11);
        $this->SetTextColor(...self::PETROL);
        $this->Cell(0, 6, $this->txt('Período: '.$this->meta['period']), 0, 1, 'L');

        if ($this->provisional) {
            $this->Ln(1.5);
            $this->SetFillColor(255, 236, 200);
            $this->SetDrawColor(230, 180, 100);
            $this->SetTextColor(140, 70, 0);
            $this->SetFont('Helvetica', 'B', 9);
            $this->Cell(0, 6, $this->txt('DOCUMENTO PROVISIONAL — contiene jornadas pendientes de confirmación'), 1, 1, 'C', true);
        }

        $this->Ln(3);
        $this->drawTableHeader();
    }

    public function Footer(): void
    {
        $this->SetY(-12);
        $this->SetFont('Helvetica', 'I', 7);
        $this->SetTextColor(120, 120, 120);
        $this->Cell(0, 5, $this->txt('Página '.$this->PageNo().'/{nb} · Documento para firma. Los fichajes originales se conservan en el sistema.'), 0, 0, 'C');
    }

    public function render(): void
    {
        $this->AddPage();
        $this->SetFont('Helvetica', '', 9);

        $confirmedSeconds = 0;
        $pendingDates = [];
        $hasConfirmedTotal = false;

        foreach ($this->days as $day) {
            $intervals = $day['intervals'] ?? [];
            if ($intervals === []) {
                $intervals = [['entrada' => '—', 'salida' => '—']];
            }

            $isProvisional = ! empty($day['provisional']);
            if ($isProvisional && ! empty($day['date_label'])) {
                $pendingDates[] = (string) $day['date_label'];
            }
            if (! $isProvisional && isset($day['day_total_seconds']) && $day['day_total_seconds'] !== null) {
                $confirmedSeconds += (int) $day['day_total_seconds'];
                $hasConfirmedTotal = true;
            }

            $breakShown = false;
            $totalShown = false;
            foreach ($intervals as $idx => $interval) {
                if ($isProvisional) {
                    $this->SetFillColor(255, 248, 230);
                } else {
                    $this->SetFillColor(255, 255, 255);
                }

                $dateCell = $idx === 0 ? (string) ($day['date_label'] ?? '') : '';
                $breakCell = '—';
                if (! $breakShown) {
                    $breakCell = (string) ($day['break_label'] ?? '—');
                    $breakShown = true;
                } else {
                    $breakCell = '';
                }
                $totalCell = '';
                if (! $totalShown) {
                    $totalCell = $isProvisional
                        ? (string) ($day['day_total_label'] ?? 'Pendiente')
                        : (string) ($day['day_total_label'] ?? '—');
                    $totalShown = true;
                }

                $row = [
                    $dateCell,
                    (string) ($interval['entrada'] ?? '—'),
                    (string) ($interval['salida'] ?? '—'),
                    $breakCell,
                    $totalCell,
                ];

                $this->ensureSpace(7);
                foreach ($row as $i => $cell) {
                    $align = $i === 0 ? 'L' : 'C';
                    $this->Cell(self::COLS[$i], 6.2, $this->txt($cell), 1, 0, $align, $isProvisional);
                }
                $this->Ln();
            }
        }

        if ($this->days === []) {
            $this->SetFont('Helvetica', 'I', 9);
            $this->Cell(0, 8, $this->txt('Sin jornadas en el periodo seleccionado.'), 0, 1, 'C');
        }

        $this->Ln(4);
        $this->SetFont('Helvetica', 'B', 11);
        $this->SetTextColor(...self::PETROL);
        $this->Cell(0, 6, $this->txt('Total del período'), 0, 1);

        if ($this->provisional) {
            $this->SetFont('Helvetica', 'B', 11);
            $this->SetTextColor(140, 70, 0);
            $partial = $hasConfirmedTotal ? $this->formatSeconds($confirmedSeconds) : '—';
            $this->Cell(0, 6, $this->txt($partial.' · DOCUMENTO PROVISIONAL'), 0, 1);
            $this->SetTextColor(40, 40, 40);
            if ($pendingDates !== []) {
                $this->SetFont('Helvetica', '', 8);
                $this->MultiCell(0, 4.5, $this->txt(
                    'Fechas pendientes de confirmación: '.implode(', ', array_values(array_unique($pendingDates)))
                    .'. Las horas de esas jornadas no se incluyen como definitivas.'
                ), 0, 'L');
            }
        } else {
            $this->SetFont('Helvetica', 'B', 14);
            $this->SetTextColor(40, 40, 40);
            $this->Cell(0, 7, $this->txt($this->formatSeconds($confirmedSeconds)), 0, 1);
        }

        $this->ensureSpace(36);
        $this->Ln(8);
        $this->SetFont('Helvetica', '', 9);
        $this->SetTextColor(40, 40, 40);
        $y = $this->GetY();
        $this->Cell(90, 5, $this->txt('Firma del empleado'), 0, 0, 'L');
        $this->SetXY(112, $y);
        $this->Cell(90, 5, $this->txt('Firma del responsable'), 0, 1, 'L');
        $this->Ln(12);
        $this->Cell(90, 0, '', 'T', 0);
        $this->Cell(10, 0, '', 0, 0);
        $this->Cell(90, 0, '', 'T', 1);
        $this->Ln(5);
        $this->Cell(0, 5, $this->txt('Fecha de firma: ______ / ______ / __________'), 0, 1, 'L');
    }

    /**
     * @param  list<array{0: string, 1: string}>  $rows
     */
    private function drawInfoBox(float $x, float $y, float $w, float $h, string $title, array $rows): void
    {
        $this->SetFillColor(255, 255, 255);
        $this->SetDrawColor(...self::BORDER);
        $this->SetLineWidth(0.25);
        $this->RoundedRect($x, $y, $w, $h, self::BOX_RADIUS, 'DF');

        $padX = 3.2;
        $this->SetXY($x + $padX, $y + 2.2);
        $this->SetFont('Helvetica', 'B', 8);
        $this->SetTextColor(...self::PETROL);
        $this->Cell($w - ($padX * 2), 4, $this->txt($title), 0, 1, 'L');

        $this->SetTextColor(50, 50, 50);
        foreach ($rows as $row) {
            [$label, $value] = $row;
            $this->SetX($x + $padX);
            $this->SetFont('Helvetica', 'B', 8);
            $this->Cell(34, 4.6, $this->txt($label.':'), 0, 0, 'L');
            $this->SetFont('Helvetica', '', 8);
            $this->Cell($w - ($padX * 2) - 34, 4.6, $this->txt($value), 0, 1, 'L');
        }
    }

    private function drawTableHeader(): void
    {
        $this->SetFillColor(37, 173, 159);
        $this->SetDrawColor(37, 173, 159);
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('Helvetica', 'B', 8);
        $headers = ['Fecha', 'Entrada validada', 'Salida validada', 'Descanso validado', 'Total horas'];
        foreach ($headers as $i => $h) {
            $this->Cell(self::COLS[$i], 6.5, $this->txt($h), 1, 0, 'C', true);
        }
        $this->Ln();
        $this->SetDrawColor(180, 180, 180);
        $this->SetTextColor(40, 40, 40);
        $this->SetFont('Helvetica', '', 9);
    }

    /**
     * Rectángulo con esquinas ligeramente redondeadas (FPDF no lo trae de serie).
     */
    private function RoundedRect(float $x, float $y, float $w, float $h, float $r, string $style = ''): void
    {
        $k = $this->k;
        $hp = $this->h;
        $op = 'S';
        if ($style === 'F') {
            $op = 'f';
        } elseif ($style === 'FD' || $style === 'DF') {
            $op = 'B';
        }

        $MyArc = 4 / 3 * (M_SQRT2 - 1);
        $this->_out(sprintf('%.2F %.2F m', ($x + $r) * $k, ($hp - $y) * $k));
        $xc = $x + $w - $r;
        $yc = $y + $r;
        $this->_out(sprintf('%.2F %.2F l', $xc * $k, ($hp - $y) * $k));
        $this->_Arc($xc + $r * $MyArc, $yc - $r, $xc + $r, $yc - $r * $MyArc, $xc + $r, $yc);
        $xc = $x + $w - $r;
        $yc = $y + $h - $r;
        $this->_out(sprintf('%.2F %.2F l', ($x + $w) * $k, ($hp - $yc) * $k));
        $this->_Arc($xc + $r, $yc + $r * $MyArc, $xc + $r * $MyArc, $yc + $r, $xc, $yc + $r);
        $xc = $x + $r;
        $yc = $y + $h - $r;
        $this->_out(sprintf('%.2F %.2F l', $xc * $k, ($hp - ($y + $h)) * $k));
        $this->_Arc($xc - $r * $MyArc, $yc + $r, $xc - $r, $yc + $r * $MyArc, $xc - $r, $yc);
        $xc = $x + $r;
        $yc = $y + $r;
        $this->_out(sprintf('%.2F %.2F l', $x * $k, ($hp - $yc) * $k));
        $this->_Arc($xc - $r, $yc - $r * $MyArc, $xc - $r * $MyArc, $yc - $r, $xc, $yc - $r);
        $this->_out($op);
    }

    private function _Arc(float $x1, float $y1, float $x2, float $y2, float $x3, float $y3): void
    {
        $h = $this->h;
        $this->_out(sprintf(
            '%.2F %.2F %.2F %.2F %.2F %.2F c ',
            $x1 * $this->k,
            ($h - $y1) * $this->k,
            $x2 * $this->k,
            ($h - $y2) * $this->k,
            $x3 * $this->k,
            ($h - $y3) * $this->k
        ));
    }

    private function ensureSpace(float $neededMm): void
    {
        if ($this->GetY() + $neededMm > ($this->GetPageHeight() - $this->bMargin)) {
            $this->AddPage();
        }
    }

    private function formatSeconds(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0:00';
        }
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);

        return sprintf('%d:%02d', $h, $m);
    }

    private function txt(string $value): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $value);

        return $converted !== false ? $converted : $value;
    }
}
