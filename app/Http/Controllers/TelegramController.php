<?php

namespace App\Http\Controllers;

use App\Models\ChatId;
use App\Models\Transaction;
use App\Traits\ResponseTrait;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramController extends Controller
{
    use ResponseTrait;
    public function handle(Request $request)
    {
        $data = $request->all();

        Log::info('Telegram Update:', $data);

        $chatId = $data['message']['chat']['id'] ?? null;
        $text = $data['message']['text'] ?? '';

        if (!$chatId) return $this->formatResponse(200, 'success', []);

        if ($text == "/start") {
            $this->handleStart($data['message']['chat']);
            return $this->formatResponse(200, 'success', []);
        }

        $chat = ChatId::where('telegram_id', $chatId)->first();
        if (!$chat) return $this->formatResponse(200, 'success', []);

        // Contoh parsing input keuangan
        // Format: -10000 makan siang
        if (preg_match('/^([+-]\d+)\s(.+)/', $text, $matches)) {
            $rawAmount = $matches[1];
            $desc = $matches[2];

            $type = str_starts_with($rawAmount, '+') ? 'income' : 'expense';
            $amount = (int) str_replace(['+', '-'], '', $rawAmount);

            $transactionDate = Carbon::now();

            DB::beginTransaction();
            try {
                $transaction = new Transaction();
                $transaction->telegram_id = $chat->id;
                $transaction->type = $type;
                $transaction->amount = $amount;
                $transaction->desc = $desc;
                $transaction->date_time = $transactionDate;
                $transaction->save();

                DB::commit();
            } catch (\Throwable $th) {
                Log::error($th);
                DB::rollBack();
                $this->sendMessage($chatId, "Pencatatan transaksi gagal, silakan hubungi administrator.");
            }

            $dateTimeFormatted = $transactionDate->format('d M Y H:i');
            $msg = ($type == 'income' ? 'Pemasukan' : 'Pengeluaran') .
                " tercatat:\n💰 Jumlah: Rp" . number_format($amount, 0, ',', '.') .
                "\n🗓️ Tanggal: $dateTimeFormatted\n📃 Keterangan: $desc";
            $this->sendMessage($chatId, $msg);
        } else if (str_starts_with(strtolower($text), 'rekap')) {
            $this->handleRekap($chatId, $text);
        } else {
            $this->sendMessage($chatId, "Format salah.\nContoh format pesan: \n-10000 makan siang\n+10000 gaji\nrekap hari ini\nrekap minggu lalu\nrekap 2 bulan terakhir");
        }

        return $this->formatResponse(200, 'success', []);
    }

    private function handleStart($data)
    {
        $chatId = $data['id'];
        $fullName = $data['first_name'] . " " . ($data['last_name'] ?? '');

        $chat = ChatId::where('telegram_id', $chatId)->first();

        // ✅ Jika sudah terdaftar
        if ($chat) {
            $this->sendMessage($chatId, "Selamat datang kembali 👋");
            return $this->formatResponse(200, 'success', []);
        }

        // ❌ Jika registrasi ditutup
        if (!$chat && env("ALLOW_REGISTRATION") != true) {
            $this->sendMessage($chatId, "Maaf, bot ini hanya untuk penggunaan pribadi 🙏");
            return $this->formatResponse(200, 'success', []);
        }

        DB::beginTransaction();

        try {
            $newChat = new ChatId();
            $newChat->telegram_id = $chatId;
            $newChat->full_name = $fullName;
            $newChat->is_active = 1;
            $newChat->save();

            DB::commit();
            $this->sendMessage($chatId, "Registrasi berhasil 🎉\nSilakan mulai mencatat keuangan.");
        } catch (\Throwable $th) {
            Log::error($th);
            DB::rollBack();
            $this->sendMessage($chatId, "Registrasi gagal");
        }
        return $this->formatResponse(200, 'success', []);
    }

    // =========================
    // PARSE RANGE
    // =========================
    private function parseRekapRange($text)
    {
        $text = strtolower($text);
        $now = Carbon::now();

        // ========================
        // RANGE (7 hari terakhir, 3 bulan terakhir, dll)
        // ========================
        if (preg_match('/(\d+)\s+hari terakhir/', $text, $m)) {
            $days = (int) $m[1];
            return [
                $now->copy()->subDays($days)->startOfDay(),
                $now->copy()->endOfDay()
            ];
        }

        if (preg_match('/(\d+)\s+minggu terakhir/', $text, $m)) {
            $weeks = (int) $m[1];
            return [
                $now->copy()->subWeeks($weeks)->startOfWeek(),
                $now->copy()->endOfWeek()
            ];
        }

        if (preg_match('/(\d+)\s+bulan terakhir/', $text, $m)) {
            $months = (int) $m[1];
            return [
                $now->copy()->subMonths($months)->startOfMonth(),
                $now
            ];
        }

        if (preg_match('/(\d+)\s+tahun terakhir/', $text, $m)) {
            $years = (int) $m[1];
            return [
                $now->copy()->subYears($years)->startOfYear(),
                $now
            ];
        }

        // ========================
        // HARIAN
        // ========================
        if (str_contains($text, 'hari ini')) {
            return [$now->copy()->startOfDay(), $now->copy()->endOfDay()];
        }

        if (str_contains($text, 'kemarin')) {
            $day = $now->copy()->subDay();
            return [$day->startOfDay(), $day->endOfDay()];
        }

        // ========================
        // MINGGUAN
        // ========================
        if (str_contains($text, 'minggu ini')) {
            return [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()];
        }

        if (preg_match('/(\d+)\s+minggu lalu/', $text, $m)) {
            $weeks = (int) $m[1];
            $start = $now->copy()->subWeeks($weeks)->startOfWeek();
            $end = $now->copy()->subWeeks($weeks)->endOfWeek();
            return [$start, $end];
        }

        if (str_contains($text, 'minggu lalu')) {
            $start = $now->copy()->subWeek()->startOfWeek();
            $end = $now->copy()->subWeek()->endOfWeek();
            return [$start, $end];
        }

        // ========================
        // BULANAN
        // ========================
        if (preg_match('/(\d+)\s+bulan lalu/', $text, $m)) {
            $months = (int) $m[1];
            $start = $now->copy()->subMonths($months)->startOfMonth();
            $end = $now->copy()->subMonths($months)->endOfMonth();
            return [$start, $end];
        }

        if (str_contains($text, 'bulan lalu')) {
            $start = $now->copy()->subMonth()->startOfMonth();
            $end = $now->copy()->subMonth()->endOfMonth();
            return [$start, $end];
        }

        if (str_contains($text, 'bulan ini')) {
            return [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()];
        }

        // ========================
        // TAHUNAN
        // ========================
        if (preg_match('/(\d+)\s+tahun lalu/', $text, $m)) {
            $years = (int) $m[1];
            $start = $now->copy()->subYears($years)->startOfYear();
            $end = $now->copy()->subYears($years)->endOfYear();
            return [$start, $end];
        }

        if (str_contains($text, 'tahun lalu')) {
            $start = $now->copy()->subYear()->startOfYear();
            $end = $now->copy()->subYear()->endOfYear();
            return [$start, $end];
        }

        if (str_contains($text, 'tahun ini')) {
            return [$now->copy()->startOfYear(), $now->copy()->endOfYear()];
        }

        return null;
    }

    // =========================
    // HANDLE REKAP
    // =========================
    private function handleRekap($chatId, $text)
    {
        $range = $this->parseRekapRange($text);

        if (!$range) {
            $this->sendMessage(
                $chatId,
                "Format tidak dikenali 😅\n\nContoh:\n" .
                    "- rekap hari ini\n" .
                    "- rekap 2 minggu lalu\n" .
                    "- rekap 3 bulan terakhir"
            );
            return $this->formatResponse(200, 'success', []);
        }

        [$start, $end] = $range;

        $transactions = Transaction::whereBetween('date_time', [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')])
            ->get();

        $income = $transactions->where('type', 'income')->sum('amount');
        $expense = $transactions->where('type', 'expense')->sum('amount');
        $balance = $income - $expense;

        // Log::info($range);
        // Log::info("$transactions, $income, $expense, $balance");

        $message =
            "📊 Rekap\n" .
            "📅 " . $start->format('d M Y') . " - " . $end->format('d M Y') . "\n\n" .
            "💰 Pemasukan: Rp" . number_format($income, 0, ',', '.') . "\n" .
            "💸 Pengeluaran: Rp" . number_format($expense, 0, ',', '.') . "\n" .
            "🧮 Saldo: Rp" . number_format($balance, 0, ',', '.');

        $this->sendMessage($chatId, $message);
        return $this->formatResponse(200, 'success', []);
    }

    private function sendMessage($chatId, $text)
    {
        $token = env('TELEGRAM_BOT_TOKEN');

        Http::post("https://api.telegram.org/bot{$token}/sendMessage", [
            'chat_id' => $chatId,
            'text' => $text
        ]);
    }
}
