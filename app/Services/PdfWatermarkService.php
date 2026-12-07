<?php

namespace App\Services;

use RuntimeException;
use App\Services\Pdf\WatermarkPdf;
use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;
use setasign\Fpdi\PdfParser\PdfParserException;
use Throwable;

/**
 * Đóng watermark vào file PDF khi nhân viên tải về (spec 3.3.2).
 *
 * Khác với watermark khi xem — vốn chỉ là lớp phủ HTML, mất ngay khi tải file
 * gốc — dấu ở đây ghi thẳng vào từng trang PDF. Bản rò rỉ ra ngoài vẫn mang tên
 * và mã truy vết của người đã tải.
 *
 * Giới hạn phải nói rõ với đội bảo mật:
 *  - Chỉ làm được với PDF. Word/Excel là định dạng nén, không chèn được text
 *    mà không dựng lại cả file.
 *  - PDF có mật khẩu hoặc dùng tính năng nén lạ thì FPDI không mở được; lúc đó
 *    trả về null để tầng gọi tự quyết định chặn hay cho tải bản gốc.
 *  - Watermark ghi vào nội dung, không phải chữ ký số: người có công cụ chỉnh
 *    PDF vẫn xóa được. Đây là biện pháp truy vết, không phải khóa cứng.
 */
class PdfWatermarkService
{
    /** Cỡ chữ tối đa (pt) của dòng họ tên và các dòng phụ. */
    private const NAME_MAX_SIZE = 80;

    private const INFO_MAX_SIZE = 24;

    /** Màu xám + độ trong suốt: đủ thấy, vẫn đọc được chữ/ảnh bên dưới. */
    private const GRAY = 110;

    private const OPACITY = 0.26;

    /**
     * Đóng watermark vào một file PDF.
     *
     * @param  string  $sourcePath  Đường dẫn tuyệt đối tới PDF gốc
     * @param  array<int, string>  $lines  Các dòng chữ đóng lên trang
     * @return string|null Đường dẫn file tạm đã đóng dấu, hoặc null nếu không xử lý được
     */
    public function stamp(string $sourcePath, array $lines): ?string
    {
        $lines = array_values(array_filter(array_map('trim', $lines)));

        if ($lines === [] || ! is_file($sourcePath)) {
            return null;
        }

        try {
            return $this->doStamp($sourcePath, $lines);
        } catch (CrossReferenceException|PdfParserException $e) {
            // PDF khóa mật khẩu hoặc cấu trúc FPDI không đọc được
            report($e);

            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function doStamp(string $sourcePath, array $lines): ?string
    {
        $pdf = new WatermarkPdf();
        $pageCount = $pdf->setSourceFile($sourcePath);

        if ($pageCount < 1) {
            return null;
        }

        for ($page = 1; $page <= $pageCount; $page++) {
            $template = $pdf->importPage($page);
            $size = $pdf->getTemplateSize($template);

            $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $pdf->useTemplate($template);

            $this->drawWatermark($pdf, $size['width'], $size['height'], $lines);
        }

        $target = tempnam(sys_get_temp_dir(), 'wm_') . '.pdf';
        $pdf->Output('F', $target);

        return is_file($target) ? $target : null;
    }

    /**
     * Vẽ watermark lên trang hiện tại.
     *
     * Một dấu lớn chạy chéo qua giữa trang, chữ mờ trong suốt: nhìn rõ là bản
     * có truy vết nhưng không che nội dung, và cắt góc trang không xoá được.
     */
    private function drawWatermark(WatermarkPdf $pdf, float $width, float $height, array $lines): void
    {
        // Tắt tự động sang trang: Cell() vẽ gần đáy trang sẽ khiến FPDF chèn
        // thêm trang mới, PDF 2 trang phình thành 18 trang.
        $pdf->SetAutoPageBreak(false);

        // Dòng đầu "Họ tên • email • giờ" tách ra: tên in to, phần còn lại in nhỏ
        // bên dưới, tiếp theo là mã truy vết.
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s*[•·|]\s*/u', $lines[0]))));
        $rows = [['text' => $this->toLatin($parts[0] ?? $lines[0]), 'style' => 'B', 'max' => self::NAME_MAX_SIZE]];

        if (count($parts) > 1) {
            $rows[] = ['text' => $this->toLatin(implode('  -  ', array_slice($parts, 1))), 'style' => '', 'max' => self::INFO_MAX_SIZE];
        }

        foreach (array_slice($lines, 1) as $line) {
            $rows[] = ['text' => $this->toLatin($line), 'style' => '', 'max' => self::INFO_MAX_SIZE];
        }

        // Một khối chữ lớn chạy chéo từ góc dưới trái lên góc trên phải, cỡ chữ
        // co theo trang để dòng dài nhất vẫn nằm gọn trên đường chéo.
        $diagonal = sqrt($width ** 2 + $height ** 2);
        $maxWidth = $diagonal * 0.72;

        foreach ($rows as $i => $row) {
            $pdf->SetFont('Helvetica', $row['style'], 10);
            $widthAt10 = max(1, $pdf->GetStringWidth($row['text']));
            $rows[$i]['size'] = max(8, min($row['max'], 10 * $maxWidth / $widthAt10));
        }

        // Chiều cao khối (pt → mm) để căn giữa theo chiều dọc của đường chéo
        $lineHeights = array_map(fn ($row) => $row['size'] * 0.3528 * 1.35, $rows);
        $blockHeight = array_sum($lineHeights);

        $cx = $width / 2;
        $cy = $height / 2;

        $pdf->SetTextColor(self::GRAY, self::GRAY, self::GRAY);
        $pdf->beginRotated(rad2deg(atan2($height, $width)), $cx, $cy, self::OPACITY);

        $y = $cy - $blockHeight / 2;
        foreach ($rows as $i => $row) {
            $y += $lineHeights[$i];
            $pdf->SetFont('Helvetica', $row['style'], $row['size']);
            $pdf->Text($cx - $pdf->GetStringWidth($row['text']) / 2, $y - $lineHeights[$i] * 0.25, $row['text']);
        }

        $pdf->endRotated();
    }

    /**
     * Chuyển tiếng Việt sang dạng không dấu.
     *
     * FPDF dùng font core chỉ hỗ trợ Latin-1, chữ có dấu sẽ ra ký tự lỗi. Bỏ dấu
     * vẫn đọc được tên người và giữ nguyên mã truy vết — thứ quan trọng nhất khi
     * điều tra rò rỉ.
     */
    private function toLatin(string $text): string
    {
        $map = [
            'à','á','ạ','ả','ã','â','ầ','ấ','ậ','ẩ','ẫ','ă','ằ','ắ','ặ','ẳ','ẵ',
            'è','é','ẹ','ẻ','ẽ','ê','ề','ế','ệ','ể','ễ',
            'ì','í','ị','ỉ','ĩ',
            'ò','ó','ọ','ỏ','õ','ô','ồ','ố','ộ','ổ','ỗ','ơ','ờ','ớ','ợ','ở','ỡ',
            'ù','ú','ụ','ủ','ũ','ư','ừ','ứ','ự','ử','ữ',
            'ỳ','ý','ỵ','ỷ','ỹ','đ',
            'À','Á','Ạ','Ả','Ã','Â','Ầ','Ấ','Ậ','Ẩ','Ẫ','Ă','Ằ','Ắ','Ặ','Ẳ','Ẵ',
            'È','É','Ẹ','Ẻ','Ẽ','Ê','Ề','Ế','Ệ','Ể','Ễ',
            'Ì','Í','Ị','Ỉ','Ĩ',
            'Ò','Ó','Ọ','Ỏ','Õ','Ô','Ồ','Ố','Ộ','Ổ','Ỗ','Ơ','Ờ','Ớ','Ợ','Ở','Ỡ',
            'Ù','Ú','Ụ','Ủ','Ũ','Ư','Ừ','Ứ','Ự','Ử','Ữ',
            'Ỳ','Ý','Ỵ','Ỷ','Ỹ','Đ',
        ];

        $plain = [
            'a','a','a','a','a','a','a','a','a','a','a','a','a','a','a','a','a',
            'e','e','e','e','e','e','e','e','e','e','e',
            'i','i','i','i','i',
            'o','o','o','o','o','o','o','o','o','o','o','o','o','o','o','o','o',
            'u','u','u','u','u','u','u','u','u','u','u',
            'y','y','y','y','y','d',
            'A','A','A','A','A','A','A','A','A','A','A','A','A','A','A','A','A',
            'E','E','E','E','E','E','E','E','E','E','E',
            'I','I','I','I','I',
            'O','O','O','O','O','O','O','O','O','O','O','O','O','O','O','O','O',
            'U','U','U','U','U','U','U','U','U','U','U',
            'Y','Y','Y','Y','Y','D',
        ];

        $text = str_replace($map, $plain, $text);

        // Dấu câu ngoài bảng mã của font core (•, –, —, “ ”...) in ra thành ký tự
        // lỗi kiểu "âĕ¢" → đổi sang dạng ASCII, ký tự còn sót thì bỏ.
        $text = str_replace(['•', '·', '–', '—', '“', '”', '‘', '’', '…'], ['-', '-', '-', '-', '"', '"', "'", "'", '...'], $text);

        return preg_replace('/[^\x20-\x7E]/', '', $text);
    }
}
