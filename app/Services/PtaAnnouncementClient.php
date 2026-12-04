<?php

namespace App\Services;

use App\SuratMasuk;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PtaAnnouncementClient
{
    public function sync(int $letterId): bool
    {
        $url = (string) config('services.pta.announcement_push_url');
        $token = (string) config('services.pta.announcement_push_token');
        if (blank($token) || !filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return false;
        }

        $letter = SuratMasuk::find($letterId, ['id', 'opsi_pengirim', 'pengirim_badilag', 'perihal', 'sifat', 'pta_announcement_at']);
        try {
            $response = Http::acceptJson()->withoutRedirecting()->withOptions(['connect_timeout' => 2])->timeout(5)
                ->withHeaders(['X-Papeda-Announcement-Token' => $token])
                ->put($url, ['id' => $letterId, 'announcement' => $letter ? $letter->ptaAnnouncementPayload() : null]);

            if ($response->ok() && ($response->json()['synced'] ?? false) === true) {
                return true;
            }

            Log::warning('Website PTA did not confirm announcement sync.', ['status' => $response->status()]);
        } catch (ConnectionException $exception) {
            Log::warning('Website PTA could not be reached during announcement sync.');
        }

        return false;
    }
}
