<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:api')->get('/user', function (Request $request) {
    return $request->user();
});

Route::get('/kalender-publik', 'PublicCalendarController@index')->name('calendar.public');
Route::get('/pengumuman-pta', 'PtaAnnouncementFeedController@index')->name('pta.announcements.feed');

Route::post('/chatbot/agenda', 'ChatbotAgendaController@index')
    ->middleware(\App\Http\Middleware\EnsureChatbotApiKey::class)
    ->name('chatbot.agenda');
