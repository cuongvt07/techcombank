<?php

namespace App\Services\Pdf;

use setasign\Fpdi\Fpdi;

/**
 * FPDI bổ sung hai thứ FPDF không có sẵn: xoay chữ và độ trong suốt.
 *
 * Cần để đóng một watermark lớn chạy chéo trang mà nội dung bên dưới vẫn đọc
 * được (chữ mờ đè lên, không che mất chữ/ảnh gốc).
 */
class WatermarkPdf extends Fpdi
{
    /** @var array<int, array{alpha: float, n?: int}> */
    protected array $extGStates = [];

    /** Bắt đầu vùng vẽ xoay $angle độ (ngược chiều kim đồng hồ) quanh điểm ($x, $y), độ mờ $alpha. */
    public function beginRotated(float $angle, float $x, float $y, float $alpha): void
    {
        $this->_out('q');

        $index = count($this->extGStates) + 1;
        $this->extGStates[$index] = ['alpha' => $alpha];
        $this->_out(sprintf('/GS%d gs', $index));

        $rad = deg2rad($angle);
        $cos = cos($rad);
        $sin = sin($rad);
        $cx = $x * $this->k;
        $cy = ($this->h - $y) * $this->k;

        $this->_out(sprintf(
            '%.5F %.5F %.5F %.5F %.2F %.2F cm 1 0 0 1 %.2F %.2F cm',
            $cos, $sin, -$sin, $cos, $cx, $cy, -$cx, -$cy,
        ));
    }

    public function endRotated(): void
    {
        $this->_out('Q');
    }

    protected function _putextgstates(): void
    {
        foreach ($this->extGStates as $index => $state) {
            $this->_newobj();
            $this->extGStates[$index]['n'] = $this->n;
            $this->_put(sprintf('<</Type /ExtGState /ca %.3F /CA %.3F /BM /Normal>>', $state['alpha'], $state['alpha']));
            $this->_put('endobj');
        }
    }

    protected function _putresources()
    {
        $this->_putextgstates();
        parent::_putresources();
    }

    protected function _putresourcedict()
    {
        parent::_putresourcedict();

        $this->_put('/ExtGState <<');
        foreach ($this->extGStates as $index => $state) {
            $this->_put('/GS' . $index . ' ' . $state['n'] . ' 0 R');
        }
        $this->_put('>>');
    }

    protected function _enddoc()
    {
        // Độ trong suốt cần PDF >= 1.4
        if ($this->extGStates !== [] && version_compare($this->PDFVersion, '1.4', '<')) {
            $this->PDFVersion = '1.4';
        }

        parent::_enddoc();
    }
}
