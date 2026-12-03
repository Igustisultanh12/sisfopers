<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\AuditLog;
use App\Mail\OtpNotificationMail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;

class MailGatewayController extends Controller
{
    // Konfigurasi SMTP (termasuk kredensial) hanya boleh diakses/diubah ADMIN.
    public function __construct()
    {
        $u = \Illuminate\Support\Facades\Auth::guard('web')->user() ?: \Illuminate\Support\Facades\Auth::guard('pju')->user();
        abort_unless($u && method_exists($u, 'hasRole') && $u->hasRole('admin'), 403, 'Hanya Administrator yang diizinkan.');
    }

    /**
     * Tampilkan halaman utama Mail Gateway
     */
    public function index()
    {
        $settings = Setting::pluck('value', 'key')->toArray();

        // Default values jika belum tersimpan di DB
        $mailConfig = [
            'mail_mailer'       => $settings['mail_mailer'] ?? config('mail.default', 'smtp'),
            'mail_host'         => $settings['mail_host'] ?? config('mail.mailers.smtp.host', 'smtp.gmail.com'),
            'mail_port'         => $settings['mail_port'] ?? config('mail.mailers.smtp.port', '587'),
            'mail_username'     => $settings['mail_username'] ?? config('mail.mailers.smtp.username', ''),
            // Kata sandi SMTP tidak dikirim ke browser; kosong = pertahankan yang tersimpan.
            'mail_password'     => '',
            'mail_password_set' => !empty($settings['mail_password'] ?? config('mail.mailers.smtp.password')),
            'mail_encryption'   => $settings['mail_encryption'] ?? config('mail.mailers.smtp.encryption', 'tls'),
            'mail_from_address' => $settings['mail_from_address'] ?? config('mail.from.address', 'no-reply@sisfoperskc.my.id'),
            'mail_from_name'    => $settings['mail_from_name'] ?? config('mail.from.name', 'Sisfoperskc'),
            'enable_email_otp'  => $settings['enable_email_otp'] ?? '1',
        ];

        return Inertia::render('Admin/MailGateway/Index', [
            'mailConfig' => $mailConfig,
        ]);
    }

    /**
     * Simpan pembaruan konfigurasi Mail Gateway
     */
    public function update(Request $request)
    {
        $request->validate([
            'mail_mailer'       => 'required|string|in:smtp,log',
            // Hanya hostname/IP (tanpa skema/slash/query) demi mencegah SSRF & injeksi.
            'mail_host'         => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'mail_port'         => 'required|numeric',
            'mail_username'     => 'nullable|string',
            'mail_password'     => 'nullable|string',
            'mail_encryption'   => 'nullable|string|in:tls,ssl,none',
            'mail_from_address' => 'required|email',
            'mail_from_name'    => 'required|string',
            'enable_email_otp'  => 'required|in:0,1',
        ], [
            'mail_mailer.required'       => 'Driver Mailer wajib dipilih.',
            'mail_host.required'         => 'SMTP Host wajib diisi.',
            'mail_port.required'         => 'SMTP Port wajib diisi.',
            'mail_from_address.required' => 'Email pengirim (From Address) wajib diisi.',
            'mail_from_address.email'    => 'Format email pengirim tidak valid.',
            'mail_from_name.required'    => 'Nama pengirim (From Name) wajib diisi.',
        ]);

        $keys = [
            'mail_mailer',
            'mail_host',
            'mail_port',
            'mail_username',
            'mail_password',
            'mail_encryption',
            'mail_from_address',
            'mail_from_name',
            'enable_email_otp',
        ];

        // Kata sandi kosong = pertahankan nilai lama.
        if (!$request->filled('mail_password')) {
            $request->merge(['mail_password' => Setting::where('key', 'mail_password')->value('value') ?? config('mail.mailers.smtp.password', '')]);
        }

        foreach ($keys as $key) {
            $val = $request->input($key, '');
            if ($key === 'mail_encryption' && $val === 'none') {
                $val = null;
            }
            Setting::updateOrCreate(
                ['key' => $key],
                ['value' => $val]
            );
        }

        // Terapkan ke file .env secara dinamis jika memungkinkan
        $this->updateEnvFile([
            'MAIL_MAILER'       => $request->mail_mailer,
            'MAIL_HOST'         => $request->mail_host,
            'MAIL_PORT'         => $request->mail_port,
            'MAIL_USERNAME'     => '"' . $request->mail_username . '"',
            'MAIL_PASSWORD'     => '"' . $request->mail_password . '"',
            'MAIL_ENCRYPTION'   => $request->mail_encryption === 'none' ? 'null' : $request->mail_encryption,
            'MAIL_FROM_ADDRESS' => '"' . $request->mail_from_address . '"',
            'MAIL_FROM_NAME'    => '"' . $request->mail_from_name . '"',
        ]);

        AuditLog::create([
            'user_id'    => Auth::id(),
            'action'     => 'UPDATE_MAIL_GATEWAY_SETTINGS',
            'model_type' => 'App\Models\Setting',
            'model_id'   => 0,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->route('admin.mail.index')->with('success', 'Konfigurasi Mail Gateway berhasil diperbarui.');
    }

    /**
     * Melakukan pengujian pengiriman email Uji Coba (Test Email)
     */
    public function testSend(Request $request)
    {
        $request->validate([
            'recipient_email' => 'required|email',
        ], [
            'recipient_email.required' => 'Alamat email penerima uji coba wajib diisi.',
            'recipient_email.email'    => 'Format alamat email penerima tidak valid.',
        ]);

        $recipient = $request->recipient_email;

        // Terapkan konfigurasi sementara untuk pengujian
        $settings = Setting::pluck('value', 'key')->toArray();
        $host     = $settings['mail_host'] ?? config('mail.mailers.smtp.host');
        $port     = $settings['mail_port'] ?? config('mail.mailers.smtp.port');
        $username = $settings['mail_username'] ?? config('mail.mailers.smtp.username');
        $password = $settings['mail_password'] ?? config('mail.mailers.smtp.password');
        $encrypt  = $settings['mail_encryption'] ?? config('mail.mailers.smtp.encryption');

        if ($encrypt === 'none') {
            $encrypt = null;
        }

        Config::set('mail.default', $settings['mail_mailer'] ?? 'smtp');
        Config::set('mail.mailers.smtp.host', $host);
        Config::set('mail.mailers.smtp.port', $port);
        Config::set('mail.mailers.smtp.username', $username);
        Config::set('mail.mailers.smtp.password', $password);
        Config::set('mail.mailers.smtp.encryption', $encrypt);
        Config::set('mail.from.address', $settings['mail_from_address'] ?? 'no-reply@sisfoperskc.my.id');
        Config::set('mail.from.name', $settings['mail_from_name'] ?? 'Sisfoperskc');

        try {
            $otpDummy = str_pad(strval(random_int(100000, 999999)), 6, '0', STR_PAD_LEFT);
            
            Mail::to($recipient)->send(
                new OtpNotificationMail(
                    'Prajurit Uji Coba',
                    '12000018012200216',
                    $otpDummy,
                    'Uji Coba Mail Gateway',
                    '10 Menit'
                )
            );

            AuditLog::create([
                'user_id'    => Auth::id(),
                'action'     => 'TEST_MAIL_GATEWAY_SEND',
                'model_type' => 'App\Models\Setting',
                'model_id'   => 0,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return back()->with('success', "Email Uji Coba berhasil dikirimkan ke {$recipient}. Silakan periksa Kotak Masuk / Spambox email tersebut.");
        } catch (\Exception $e) {
            Log::error("Gagal uji coba Mail Gateway ke {$recipient}: " . $e->getMessage());
            return back()->with('error', 'Gagal mengirim email uji coba: ' . $e->getMessage());
        }
    }

    /**
     * Update .env file helper
     */
    private function updateEnvFile(array $data)
    {
        $envFile = base_path('.env');
        if (!file_exists($envFile)) {
            return;
        }

        // Jangan melonggarkan izin .env menjadi world-writable; jika tak bisa ditulis,
        // cukup simpan di database dan lewati penulisan file.
        if (!is_writable($envFile)) {
            \Illuminate\Support\Facades\Log::warning("File .env tidak memiliki izin tulis (Permission Denied). Pengaturan Mail Gateway tetap disimpan di database.");
            return;
        }

        try {
            $content = file_get_contents($envFile);

            foreach ($data as $key => $value) {
                // Cegah injeksi baris .env: buang CR/LF/null sehingga nilai tidak bisa
                // menambah/menimpa variabel environment lain (mis. APP_DEBUG, DB_*).
                $value = str_replace(["\r", "\n", "\0"], '', (string) $value);
                // Netralkan '$' dan '\' agar tidak diperlakukan sebagai backreference oleh preg_replace.
                $replacement = addcslashes("{$key}={$value}", '\\$');
                $pattern = "/^{$key}=.*/m";
                if (preg_match($pattern, $content)) {
                    $content = preg_replace($pattern, $replacement, $content);
                } else {
                    $content .= "\n{$key}={$value}";
                }
            }

            file_put_contents($envFile, $content);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Gagal file_put_contents .env: " . $e->getMessage());
        }
    }
}
