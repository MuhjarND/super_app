<?php

namespace App\Http\Controllers;

use App\ShortLink;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShortLinkController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            if (!Schema::hasTable('short_links')) {
                abort_if($request->routeIs('short-links.open'), 404);
                abort(503, 'Shorten Link belum siap. Jalankan migrasi database.');
            }
            return $next($request);
        });
    }

    public function index(Request $request)
    {
        $links = ShortLink::where('user_id', $request->user()->id)->latest('id')->paginate(20);

        return view('short-links.index', ['links' => $links, 'link' => new ShortLink(), 'reservedAliases' => ShortLink::reservedAliases()]);
    }

    public function store(Request $request)
    {
        $link = new ShortLink();
        $link->user_id = $request->user()->id;
        $this->save($request, $link);

        return redirect()->route('short-links.index')->with('success', 'Tautan pendek berhasil dibuat.');
    }

    public function edit(Request $request, $id)
    {
        $link = ShortLink::where('user_id', $request->user()->id)->findOrFail($id);

        return view('short-links.edit', compact('link'));
    }

    public function update(Request $request, $id)
    {
        $link = ShortLink::where('user_id', $request->user()->id)->findOrFail($id);
        $this->save($request, $link);

        return redirect()->route('short-links.index')->with('success', 'Tautan pendek berhasil diperbarui.');
    }

    public function open(Request $request, string $alias)
    {
        $alias = strtolower($alias);
        if ($request->routeIs('short-links.open')) {
            abort_if(isset(ShortLink::reservedAliases()[$alias]), 404);
        }
        $link = ShortLink::where('alias', $alias)->where('is_active', true)->firstOrFail();

        return redirect()->away($link->destination_url, 302, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private function save(Request $request, ShortLink $link): void
    {
        if (is_string($request->input('alias'))) {
            $request->merge(['alias' => strtolower($request->input('alias'))]);
        }

        $uniqueAlias = Rule::unique('short_links', 'alias');
        if ($link->exists) {
            $uniqueAlias->ignore($link->id);
        }
        $data = $request->validate([
            'alias' => ['bail', $link->exists ? 'required' : 'nullable', 'string', 'regex:/^[a-z0-9][a-z0-9_-]{0,63}$/D', $uniqueAlias],
            'destination_url' => ['bail', 'required', 'string', 'max:2048', 'url', function ($attribute, $value, $fail) {
                $parts = parse_url($value);
                if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])
                    || isset($parts['user']) || isset($parts['pass']) || strpos($value, '\\') !== false) {
                    $fail('Gunakan URL HTTP atau HTTPS yang valid tanpa informasi login.');
                }
            }],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ], [
            'alias.required' => 'Isi nama tautan.',
            'alias.string' => 'Nama tautan harus berupa teks.',
            'alias.regex' => 'Nama tautan harus diawali huruf atau angka dan maksimal 64 karakter. Gunakan huruf, angka, tanda hubung, atau garis bawah.',
            'alias.unique' => 'Nama tautan sudah dipakai. Pilih nama lain.',
            'destination_url.required' => 'Isi URL tujuan.',
            'destination_url.url' => 'Masukkan URL tujuan yang valid, dimulai dengan http:// atau https://.',
            'destination_url.max' => 'URL tujuan maksimal 2.048 karakter.',
        ]);

        $alias = $data['alias'] ?? null;
        $reserved = ShortLink::reservedAliases();
        if ($alias !== null && $alias !== $link->alias && isset($reserved[$alias])) {
            throw ValidationException::withMessages(['alias' => 'Nama ini sudah dipakai oleh PAPEDA. Pilih nama lain.']);
        }

        $link->fill($data);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $link->alias = $alias ?? Str::lower(Str::random(8));
            if ($alias === null && isset($reserved[$link->alias])) {
                continue;
            }
            try {
                $link->save();
                return;
            } catch (QueryException $exception) {
                if (!in_array((string) $exception->getCode(), ['23000', '23505'], true)
                    || !ShortLink::where('alias', $link->alias)->where('id', '!=', $link->id ?? 0)->exists()) {
                    throw $exception;
                }
                if ($alias !== null) {
                    throw ValidationException::withMessages(['alias' => 'Nama tautan sudah dipakai. Pilih nama lain.']);
                }
            }
        }
        throw ValidationException::withMessages(['alias' => 'Kode otomatis belum dapat dibuat. Coba lagi atau pilih nama sendiri.']);
    }
}
