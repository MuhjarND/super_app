<?php

namespace Tests\Feature;

use App\ShortLink;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ShortLinkTest extends TestCase
{
    public function test_custom_links_are_public_but_only_the_owner_can_manage_them(): void
    {
        $this->get('/nama-belum-terdaftar')->assertNotFound();
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->rememberToken();
            $table->timestamps();
        });
        require_once database_path('migrations/2026_12_12_000001_create_short_links_table.php');
        (new \CreateShortLinksTable())->up();

        $owner = User::create(['name' => 'Pemilik tautan']);
        $other = User::create(['name' => 'Pegawai lain']);
        foreach ([$owner, $other] as $user) {
            $user->setRelation('roles', collect());
            $user->setRelation('activeJabatanDelegations', collect());
        }

        $data = ['alias' => 'Agenda_Rapat', 'destination_url' => 'https://example.org/agenda?a=1#jadwal'];
        $this->post(route('short-links.store'), $data)->assertRedirect(route('login'));
        $this->actingAs($owner);
        foreach (['Dashboard', 'login', 'api', 'admin', 'css', 'l', 's'] as $reserved) {
            $this->postJson(route('short-links.store'), array_replace($data, ['alias' => $reserved]))
                ->assertJsonValidationErrors('alias');
        }
        $this->actingAs($owner)->post(route('short-links.store'), $data + ['user_id' => $other->id])
            ->assertRedirect(route('short-links.index'))->assertSessionHasNoErrors();
        $link = ShortLink::firstOrFail();
        $this->assertSame('agenda_rapat', $link->alias);
        $this->assertEquals($owner->id, $link->user_id);

        Auth::logout();
        $this->assertSame(url('/agenda_rapat'), route('short-links.open', ['alias' => $link->alias]));
        $redirect = $this->get('/AGENDA_RAPAT?next=https://example.net');
        $redirect->assertRedirect($data['destination_url'])->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $redirect->headers->get('Cache-Control'));
        $this->get('/l/agenda_rapat')->assertRedirect($data['destination_url']);

        $legacy = new ShortLink(['alias' => 'dashboard', 'destination_url' => $data['destination_url']]);
        $legacy->user_id = $owner->id;
        $legacy->save();
        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->get('/DASHBOARD')->assertNotFound();
        $this->get('/l/dashboard')->assertRedirect($data['destination_url']);

        $this->actingAs($other)->postJson(route('short-links.store'), $data)->assertJsonValidationErrors('alias');
        $this->get(route('short-links.edit', $link->id))->assertNotFound();
        $update = route('short-links.update', $link->id);
        $this->put($update, $data)->assertNotFound();

        $this->actingAs($owner);
        foreach (['javascript:alert(1)', 'ftp://example.org/file', 'https://user:password@example.org'] as $invalidUrl) {
            $this->putJson($update, array_replace($data, ['destination_url' => $invalidUrl]))
                ->assertJsonValidationErrors('destination_url');
        }
        $this->putJson($update, array_replace($data, ['alias' => 'nama/salah']))
            ->assertJsonValidationErrors('alias');
        $this->putJson($update, array_replace($data, ['alias' => 'icons']))
            ->assertJsonValidationErrors('alias');
        $this->put($update, ['alias' => 'agenda-baru', 'destination_url' => 'https://example.org/baru', 'is_active' => 0])
            ->assertSessionHasNoErrors();
        $this->get('/l/agenda_rapat')->assertNotFound();
        $this->get('/l/agenda-baru')->assertNotFound();
        $this->get('/agenda-baru')->assertNotFound();
        $this->put($update, ['alias' => 'agenda-baru', 'destination_url' => 'https://example.org/baru', 'is_active' => 1])
            ->assertSessionHasNoErrors();
        $this->get('/agenda-baru')->assertRedirect('https://example.org/baru');

        $this->post(route('short-links.store'), ['destination_url' => 'http://example.org/document'])
            ->assertSessionHasNoErrors();
        $generated = ShortLink::latest('id')->firstOrFail();
        $this->assertRegExp('/^[a-z0-9]{8}$/', $generated->alias);
        $this->get('/' . $generated->alias)->assertRedirect('http://example.org/document');
    }
}
