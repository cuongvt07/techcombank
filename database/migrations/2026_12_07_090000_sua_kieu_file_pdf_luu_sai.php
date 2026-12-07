<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * File PDF tải lên từ trình duyệt gửi kiểu "application/octet-stream" bị lưu sai
 * mime_type → khung xem tài liệu không nhúng được, báo "cần mở bằng ứng dụng".
 * Sửa lại kiểu cho các file có đuôi .pdf.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('stored_files')
            ->whereRaw('LOWER(extension) = ?', ['pdf'])
            ->where(fn ($q) => $q->whereNull('mime_type')->orWhere('mime_type', '!=', 'application/pdf'))
            ->update(['mime_type' => 'application/pdf']);

        DB::table('document_versions')
            ->whereRaw('LOWER(original_filename) LIKE ?', ['%.pdf'])
            ->where(fn ($q) => $q->whereNull('mime_type')->orWhere('mime_type', '!=', 'application/pdf'))
            ->update(['mime_type' => 'application/pdf']);
    }

    public function down(): void
    {
        // Không hoàn tác: kiểu cũ là kiểu sai.
    }
};
