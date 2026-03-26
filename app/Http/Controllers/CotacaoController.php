<?php

namespace App\Http\Controllers;

use App\Events\CotacaoAtribuida;
use App\Events\CotacaoAtualizada;
use App\Events\CotacaoConvertida;
use App\Events\CotacaoExcluida;
use App\Events\RotacaoAtualizada;
use App\Models\Cotacao;
use App\Models\Questionario;
use App\Services\RotacaoVendedoresService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class CotacaoController extends Controller
{
    /** Monta a query com TODOS os mesmos filtros do index() */
    protected function buildFilteredQuery(Request $request): Builder
    {
        $u = $request->user();

        $q = Cotacao::query()
            ->with(['vendedor:id,name', 'recepcionista:id,name', 'questionario:id,cotacao_id,status']);

        // 🔒 Vendedor só vê as suas (exceto recepção)
        if ($u->role === 'user' && !$request->boolean('somente_recepcao')) {
            $q->where('vendedor_id', $u->id);
        }

        // 🎯 Recepção
        if ($request->boolean('somente_recepcao')) {
            $q->whereNull('vendedor_id')->where('status', 'novo');
        } else {
            if ($request->filled('status')) {
                $q->where('status', $request->string('status'));
            }
            if ($request->filled('vendedor_id')) {
                $q->where('vendedor_id', (int) $request->vendedor_id);
            }
        }

        // 🔎 Busca
        if ($request->filled('busca')) {
            $b = '%' . $request->string('busca') . '%';
            $q->where(function ($w) use ($b) {
                $w->where('nome_razao', 'like', $b)
                    ->orWhere('telefone', 'like', $b)
                    ->orWhere('email', 'like', $b);
            });
        }

        // 🧩 NOVO: subfiltro (status_detalhe)
        if ($request->filled('status_detalhe')) {
            $q->where('status_detalhe', $request->string('status_detalhe'));
        }

        // 📅 Período
        $ano = (int) $request->query('ano', 0);
        $mes = (int) $request->query('mes', 0);
        $dia = (string) $request->query('dia', '');

        if ($dia !== '') {
            $q->whereDate('created_at', $dia);
        } elseif ($ano > 0 && $mes > 0) {
            $inicio = Carbon::createFromDate($ano, $mes, 1)->startOfDay();
            $fim    = (clone $inicio)->endOfMonth();
            $q->whereBetween('created_at', [$inicio, $fim]);
        } elseif ($ano > 0) {
            $inicio = Carbon::createFromDate($ano, 1, 1)->startOfDay();
            $fim    = (clone $inicio)->endOfYear();
            $q->whereBetween('created_at', [$inicio, $fim]);
        }

        return $q;
    }

    public function index(Request $request)
    {
        $q = $this->buildFilteredQuery($request);

        // ✅ ORDEM determinística para cursor
        $q->orderByDesc('id');

        $perPage = (int) $request->query('per_page', 10);

        $base = clone $q;
        try {
            $results = $q->cursorPaginate($perPage)->withQueryString();
        } catch (\Throwable $e) {
            Log::warning('Cursor inválido em /cotacoes', [
                'cursor' => $request->query('cursor'),
                'msg' => $e->getMessage(),
            ]);
            $results = $base->cursorPaginate($perPage, ['*'], 'cursor', null)->withQueryString();
        }

        return response()->json([
            'data'        => $results->items(),
            'next_cursor' => $results->nextCursor()?->encode(),
            'has_more'    => $results->hasMorePages(),
        ]);
    }


    protected function mapaSubstatus(): array
    {
        return [
            'aprovada'       => ['Aprovada'],
            'em_atendimento' => ['Aguardando contato', 'Em contato'],
            'negociacao'     => ['Análise de valores', 'Pendente de documentação', 'Previsão de fechar no próximo mês'],
            'recusado'       => ['Número Errado', 'Restrição no nome', 'Cliente sem resposta', 'Cliente mora em outro estado', 'Falta de documentação', 'Motorista de Aplicativo', 'Outro'],
            // 'convertido'     => [], // sem detalhe
            // 'novo'           => [], // sem detalhe
        ];
    }

    /** 👉 Contagem por status e por substatus (respeita todos os filtros) */
    public function contagem(Request $request)
    {
        $q = $this->buildFilteredQuery($request);

        // 1) total por status
        $totaisPorStatus = (clone $q)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        // 2) totais por (status, status_detalhe)
        $linhasDetalhe = (clone $q)
            ->selectRaw('status, COALESCE(status_detalhe, "_sem") as detalhe, COUNT(*) as total')
            ->groupBy('status', 'detalhe')
            ->get();

        $mapa = $this->mapaSubstatus();
        $statusOrdem = ['novo', 'em_atendimento', 'negociacao', 'recusado', 'aprovada', 'convertido'];

        // estrutura base com zeros
        $saida = [];
        foreach ($statusOrdem as $s) {
            $saida[$s] = [
                'total'    => (int) ($totaisPorStatus[$s] ?? 0),
                'detalhes' => [],
            ];

            // preenche as chaves conhecidas do substatus com 0
            if (!empty($mapa[$s])) {
                foreach ($mapa[$s] as $det) {
                    $saida[$s]['detalhes'][$det] = 0;
                }
            } else {
                // statuses sem substatus previstos → usar chave "_sem"
                $saida[$s]['detalhes']['_sem'] = 0;
            }
        }

        // injeta os totais reais
        foreach ($linhasDetalhe as $row) {
            $s   = (string) $row->status;
            $det = (string) $row->detalhe;  // pode ser "_sem"
            $qt  = (int) $row->total;

            if (!array_key_exists($s, $saida)) {
                // status fora da ordem conhecida (proteção)
                $saida[$s] = ['total' => (int) ($totaisPorStatus[$s] ?? 0), 'detalhes' => []];
            }

            if (!empty($mapa[$s])) {
                // só considera detalhes previstos; nulos/inesperados não entram
                if (in_array($det, $mapa[$s], true)) {
                    $saida[$s]['detalhes'][$det] = $qt;
                }
            } else {
                // status sem substatus previstos → acumula tudo em "_sem"
                $saida[$s]['detalhes']['_sem'] = $qt;
            }
        }

        $totalGeral = array_sum(array_map(fn($v) => $v['total'], $saida));

        return response()->json([
            'counts'      => $saida,
            'total_geral' => $totalGeral,
        ]);
    }

    public function atribuir(Request $request, Cotacao $cotacao)
    {
        // somente recepcao/supervisor/diretoria
        if (!in_array($request->user()->role, ['recepcao', 'supervisor', 'diretoria'])) {
            return response()->json(['error' => 'Sem permissão'], 403);
        }

        $data = $request->validate([
            'vendedor_id' => 'required|exists:users,id',
            'sem_rotacao'   => 'sometimes|boolean'
        ]);

        $cotacao->vendedor_id = $data['vendedor_id'];
        $cotacao->recepcionista_id = $request->user()->id;

        if ($cotacao->status === 'novo') $cotacao->status = 'em_atendimento';

        $cotacao->save();
        $cotacao->refresh(); // reforço, garante que o vendedor_id esteja visível

        if (empty($data['sem_rotacao'])) {
            $dadosRotacao = app(RotacaoVendedoresService::class)->calcular($cotacao);
            event(new RotacaoAtualizada($dadosRotacao));
        }

        event(new CotacaoAtribuida($cotacao));


        return response()->json(['message' => 'Atribuída com sucesso']);
    }

    public function atualizarStatus(Request $request, Cotacao $cotacao)
    {
        $usuario = $request->user();
        $pode = in_array($usuario->role, ['supervisor', 'diretoria'])
            || ($usuario->role === 'user' && $cotacao->vendedor_id === $usuario->id);
        if (!$pode) return response()->json(['error' => 'Sem permissão'], 403);

        // status geral
        $request->validate([
            'status' => 'required|in:em_atendimento,negociacao,recusado,convertido,aprovada'
        ]);

        // detalhe opcional, mas controlado por lista (lado servidor)
        $validos = [
            'aprovada'      => ['Aprovada'], // sem detalhe
            'em_atendimento' => ['Aguardando contato', 'Em contato'],
            'negociacao'     => ['Análise de valores', 'Pendente de documentação', 'Previsão de fechar no próximo mês'],
            'recusado'       => ['Número Errado', 'Restrição no nome', 'Cliente sem resposta', 'Cliente mora em outro estado', 'Falta de documentação', 'Motorista de Aplicativo', 'Outro'],
            'convertido'     => [], // sem detalhe
        ];

        $status = $request->string('status')->toString();
        $detalhe = $request->string('status_detalhe')->toString();

        if ($status !== 'convertido') {
            // quando não convertido, se vier detalhe, precisa ser válido
            if ($detalhe !== '' && !in_array($detalhe, $validos[$status] ?? [], true)) {
                return response()->json(['error' => 'status_detalhe inválido para o status'], 422);
            }
        }

        // regra do "Outro"
        $motivo = $request->string('motivo_recusa')->toString();
        if ($status === 'recusado' && $detalhe === 'Outro' && $motivo === '') {
            return response()->json(['error' => 'motivo_recusa é obrigatório quando detalhe=Outro'], 422);
        }

        $cotacao->status = $status;
        $cotacao->status_detalhe = $detalhe ?: null;
        $cotacao->motivo_recusa = ($status === 'recusado') ? ($motivo ?: ($detalhe !== 'Outro' ? $detalhe : null)) : null;
        //       ↑ se recusado e não for "Outro", opcionalmente gravamos o próprio detalhe em motivo_recusa (fica documentado)
        $cotacao->save();

        event(new CotacaoAtualizada($cotacao));

        return response()->json(['message' => 'Status atualizado']);
    }

    public function converter(Request $request, Cotacao $cotacao)
    {
        $usuario = $request->user();
        $pode = in_array($usuario->role, ['supervisor', 'diretoria'])
            || ($usuario->role === 'user' && $cotacao->vendedor_id === $usuario->id);

        if (!$pode) return response()->json(['error' => 'Sem permissão'], 403);

        // cria Questionario pré-preenchido com o mínimo necessário
        $dados = [
            'tipo'          => $cotacao->pessoa,               // 'pf' | 'pj'
            'nome'          => $cotacao->nome_razao,
            'telefone'      => $cotacao->telefone,
            'email'         => $cotacao->email,
            'origem'        => $cotacao->origem,
            'mensagem'      => $cotacao->mensagem,
            'tipo_veiculo'  => $cotacao->tipo_veiculo,
            'modelo_veiculo' => $cotacao->modelo_veiculo,
            'data_precisa'  => optional($cotacao->data_precisa)->format('Y-m-d'),
            'tempo_locacao' => $cotacao->tempo_locacao,
        ];

        $questionario = Questionario::create([
            'tipo'   => $cotacao->pessoa,           // seu model já aceita 'pf'|'pj'
            'dados'  => $dados,
            'status' => 'pendente',
            'user_id' => $usuario->id,               // quem está convertendo (ajuste se quiser outro dono)
        ]);

        $cotacao->status = 'convertido';
        $cotacao->save();

        event(new CotacaoConvertida($cotacao));

        return response()->json([
            'message' => 'Convertido em questionário',
            'questionario_id' => $questionario->id
        ], 201);
    }

    public function buscar(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        return Cotacao::query()
            ->select('id', 'nome_razao', 'status', 'status_detalhe')
            ->where('status', '!=', 'convertido')
            ->whereDoesntHave('questionario')
            ->when($q !== '', function ($w) use ($q) {
                $w->where(function ($x) use ($q) {
                    $x->where('nome_razao', 'like', "%{$q}%")
                        ->orWhere('id', $q);
                });
            })
            ->orderByDesc('id')
            ->limit(10)
            ->get();
    }

    public function totalHoje()
    {
        $hoje = Carbon::today()->toDateString();

        $total = Cotacao::whereDate('created_at', $hoje)->count();

        return response()->json([
            'data'  => $hoje,
            'total' => $total,
        ]);
    }

    // app/Http/Controllers/CotacaoController.php
    public function destroy(Request $request, Cotacao $cotacao)
    {
        $usuario = $request->user();
        $role = $usuario->role;

        $isRecepcao   = $role === 'recepcao';
        $isSupervisor = $role === 'supervisor';
        $isDiretoria  = $role === 'diretoria';

        // 🔒 Regra: recepção só pode apagar se ainda não atribuída
        if ($isRecepcao) {
            $autorizado = ($cotacao->status === 'novo') && is_null($cotacao->vendedor_id);
        } else {
            $autorizado = $isSupervisor || $isDiretoria;
        }

        if (!$autorizado) {
            return response()->json(['error' => 'Sem permissão'], 403);
        }

        $id = $cotacao->id;
        $cotacao->delete();

        event(new CotacaoExcluida($id));

        return response()->json(['message' => "Cotação #$id excluída com sucesso"]);
    }
}
