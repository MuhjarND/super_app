<?php

namespace App\Http\Controllers;

use App\SuratMasuk;
use Illuminate\Http\Request;

class PtaAnnouncementFeedController extends Controller
{
    public function index(Request $request)
    {
        $token = (string) config('services.pta.announcement_token');
        if ($token === '' || !hash_equals($token, (string) $request->header('X-Papeda-Announcement-Token', ''))) {
            return response()->json(['message' => 'Unauthorized.'], 401)->header('Cache-Control', 'no-store');
        }

        $announcements = SuratMasuk::query()
            ->where('sifat', 'biasa')
            ->whereNotNull('pta_announcement_at')
            ->orderBy('id')
            ->get(['id', 'opsi_pengirim', 'pengirim_badilag', 'perihal', 'sifat', 'pta_announcement_at'])
            ->map(function (SuratMasuk $letter) {
                return ['id' => $letter->id] + $letter->ptaAnnouncementPayload();
            });

        return response()->json(['announcements' => $announcements])->header('Cache-Control', 'no-store');
    }
}
