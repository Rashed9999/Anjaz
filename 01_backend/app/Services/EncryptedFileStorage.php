<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Encrypt new identity documents with authenticated encryption; read older CTR files in place. */
class EncryptedFileStorage
{
    private const GCM_NONCE_BYTES = 12;
    private const GCM_TAG_BYTES = 16;

    private readonly string $key;

    public function __construct()
    {
        $encKey = config('amial.encryption.pii_key') ?? env('AMIAL_PII_ENCRYPTION_KEY');
        $decoded = base64_decode($encKey ?: '', true);
        if ($decoded === false || strlen($decoded) !== 32) {
            throw new RuntimeException('AMIAL_PII_ENCRYPTION_KEY not configured properly');
        }
        $this->key = $decoded;
    }

    /**
     * شفر ملف uploaded وخزنه في disk.
     *
     * @param UploadedFile|string $file UploadedFile أو path للملف الموجود
     * @param string $directory المجلد في الـ disk
     * @param string $disk اسم الـ disk (default: local)
     * @return string الـ path المخزن (يبدأ بـ $directory/)
     */
    public function encryptAndStore(
        UploadedFile|string $file,
        string $directory = 'encrypted',
        string $disk = 'local',
    ): string {
        $sourcePath = $file instanceof UploadedFile
            ? $file->getRealPath()
            : $file;

        if (!file_exists($sourcePath)) {
            throw new RuntimeException("Source file not found: {$sourcePath}");
        }

        $targetPath = trim($directory, '/') . '/' . Str::ulid() . '.v2.enc';
        $plaintext = file_get_contents($sourcePath);
        if ($plaintext === false) {
            throw new RuntimeException('Cannot read source file');
        }

        $nonce = random_bytes(self::GCM_NONCE_BYTES);
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->documentKey(),
            OPENSSL_RAW_DATA, $nonce, $tag, $targetPath, self::GCM_TAG_BYTES);
        if ($ciphertext === false || !Storage::disk($disk)->put($targetPath, "\x02" . $nonce . $tag . $ciphertext)) {
            throw new RuntimeException('Could not store encrypted document');
        }

        return $targetPath;
    }

    /**
     * فك تشفير ملف وأرجع المحتوى binary (للـ HTTP response).
     */
    public function decryptToBinary(string $path, string $disk = 'local'): string
    {
        $diskStorage = Storage::disk($disk);
        if (!$diskStorage->exists($path)) {
            throw new RuntimeException("Encrypted file not found: {$path}");
        }

        $encrypted = $diskStorage->get($path);
        if (!is_string($encrypted)) {
            throw new RuntimeException('Could not read encrypted document');
        }

        // Select the format from the recorded path to prevent a header downgrade.
        if (str_ends_with($path, '.v2.enc')) {
            $header = 1 + self::GCM_NONCE_BYTES + self::GCM_TAG_BYTES;
            if (strlen($encrypted) < $header || $encrypted[0] !== "\x02") {
                throw new RuntimeException('Invalid authenticated document header');
            }
            $nonce = substr($encrypted, 1, self::GCM_NONCE_BYTES);
            $tag = substr($encrypted, 1 + self::GCM_NONCE_BYTES, self::GCM_TAG_BYTES);
            $plaintext = openssl_decrypt(substr($encrypted, $header), 'aes-256-gcm',
                $this->documentKey(), OPENSSL_RAW_DATA, $nonce, $tag, $path);
        } else {
            if (strlen($encrypted) < 17 || $encrypted[0] !== "\x01") {
                throw new RuntimeException('Invalid legacy document header');
            }
            $plaintext = openssl_decrypt(substr($encrypted, 17), 'aes-256-ctr',
                $this->key, OPENSSL_RAW_DATA, substr($encrypted, 1, 16));
        }

        if ($plaintext === false) {
            throw new RuntimeException('File decryption failed');
        }

        return $plaintext;
    }

    private function documentKey(): string
    {
        return hash_hkdf('sha256', $this->key, 32, 'amial-document-gcm-v2');
    }

    /**
     * فك التشفير إلى temp file (للـ libraries التي تحتاج path).
     * تذكر حذف الـ temp file بعد الاستخدام!
     */
    public function decryptToTemp(string $path, string $disk = 'local'): string
    {
        $binary = $this->decryptToBinary($path, $disk);
        $tempPath = tempnam(sys_get_temp_dir(), 'amial_dec_');
        file_put_contents($tempPath, $binary);
        return $tempPath;
    }

    /**
     * احذف ملف encrypted.
     */
    public function delete(string $path, string $disk = 'local'): bool
    {
        return Storage::disk($disk)->delete($path);
    }

    /**
     * فحص أن ملف existe و encrypted (يبدأ بـ version byte).
     */
    public function exists(string $path, string $disk = 'local'): bool
    {
        return Storage::disk($disk)->exists($path);
    }
}
