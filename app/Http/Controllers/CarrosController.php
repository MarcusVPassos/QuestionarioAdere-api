<?php

namespace App\Http\Controllers;

use App\Models\Carro;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class CarrosController extends Controller
{
    private function podeGerenciarMarketing(Request $request): bool
    {
        $role = $request->user()?->role;
        return in_array($role, ['diretoria','marketing'], true);
    }

    public function index(Request $request) {
        $tipo   = $request->query('tipo');
        $modelo = $request->query('modelo');

        $q = Carro::query()
            ->with('modelo:id,nome,tipo')
            ->where('ativo', true)
            ->when($modelo, fn($w) => $w->whereHas('modelo', fn($m) => $m->where('nome', $modelo)))
            ->when($tipo, function($w) use ($tipo) {
                $w->where(function($x) use ($tipo) {
                    $x->whereHas('modelo', fn($m) => $m->where('tipo', $tipo))
                      ->orWhereJsonContains('tipos', $tipo);
                });
            })
            ->orderBy('titulo');

        return $q->get();
    }

    public function store(Request $request) {
        if (!$this->podeGerenciarMarketing($request)) {
            return response()->json(['error'=>'Sem permissão'], 403);
        }
        if ($request->has('ativo')) $request->merge(['ativo' => $request->boolean('ativo')]);

        $data = $request->validate([
            'modelo_id'   => 'required|exists:modelos,id',
            'titulo'      => 'required|string',
            'imagem'      => 'nullable|image|max:5120',
            'imagem_url'  => 'nullable|string',
            'tipos'       => 'nullable|array',
            'tipos.*'     => ['string', Rule::exists('tipos','nome')->where('ativo', 1)],
            'ativo'       => 'boolean',
        ]);

        if (!$request->hasFile('imagem') && empty($data['imagem_url'])) {
            return response()->json(['error' => 'Envie "imagem" (arquivo) ou "imagem_url" (string).'], 422);
        }

        $publicUrl = $data['imagem_url'] ?? null;
        if ($request->hasFile('imagem')) {
            $path = $request->file('imagem')->store('carros', 'public');
            $publicUrl = asset('storage/' . $path);
        }

        $carro = Carro::create([
            'modelo_id'  => $data['modelo_id'],
            'titulo'     => $data['titulo'],
            'imagem_url' => $publicUrl,
            'tipos'      => $data['tipos'] ?? null,
            'ativo'      => $data['ativo'] ?? true,
        ]);

        return response()->json($carro, 201);
    }

    public function update(Request $request, Carro $carro) {
        if (!$this->podeGerenciarMarketing($request)) {
            return response()->json(['error'=>'Sem permissão'], 403);
        }
        if ($request->has('ativo')) $request->merge(['ativo' => $request->boolean('ativo')]);

        $data = $request->validate([
            'modelo_id'   => 'required|exists:modelos,id',
            'titulo'      => 'required|string',
            'imagem'      => 'nullable|image|max:5120',
            'imagem_url'  => 'nullable|string',
            'tipos'       => 'nullable|array',
            'tipos.*'     => ['string', Rule::exists('tipos','nome')->where('ativo', 1)],
            'ativo'       => 'boolean',
        ]);

        $publicUrl = $carro->imagem_url;

        if ($request->hasFile('imagem')) {
            $this->deleteIfPublic($carro->imagem_url);
            $path = $request->file('imagem')->store('carros', 'public');
            $publicUrl = asset('storage/' . $path);
        } elseif (!empty($data['imagem_url'])) {
            $publicUrl = $data['imagem_url'];
        }

        $carro->update([
            'modelo_id'  => $data['modelo_id'],
            'titulo'     => $data['titulo'],
            'imagem_url' => $publicUrl,
            'tipos'      => $data['tipos'] ?? null,
            'ativo'      => $data['ativo'] ?? $carro->ativo,
        ]);

        return response()->json($carro);
    }

    public function destroy(Request $request, Carro $carro) {
        if (!$this->podeGerenciarMarketing($request)) {
            return response()->json(['error'=>'Sem permissão'], 403);
        }
        $this->deleteIfPublic($carro->imagem_url);
        $carro->delete();
        return response()->json(['message'=>'Excluído']);
    }

    private function deleteIfPublic(?string $publicUrl): void
    {
        if (!$publicUrl) return;

        $path = null;
        if (str_starts_with($publicUrl, '/storage/')) {
            $path = substr($publicUrl, strlen('/storage/'));
        } else {
            $pos = strpos($publicUrl, '/storage/');
            if ($pos !== false) $path = substr($publicUrl, $pos + strlen('/storage/'));
        }

        if ($path) Storage::disk('public')->delete($path);
    }
}
