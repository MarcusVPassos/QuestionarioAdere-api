<?php

namespace App\Console\Commands;

use App\Models\Cotacao;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use SplFileObject;

class ImportCotacoesRecepcao extends Command
{
    protected $signature = 'cotacoes:import-recepcao 
                        {path : Caminho do CSV}
                        {--dry-run : Apenas simula sem gravar}
                        {--delimiter= : Força delimitador ("," ou ";")}
                        {--somente-com-vendedor : Importa apenas linhas com vendedor identificado}';

    protected $description = 'Importa cotações antigas (Recepção) para a tabela cotacoes preservando dados existentes com mapeamento de atendentes/vendedores.';

    private array $mapRecepcionista = [
        'hellen@aderelocadora.com.br'    => 'Hellen',
        'danielle@aderelocadora.com.br'  => 'Danielle',
        'julia@aderelocadora.com.br'     => 'Recepção',
        'juliana@aderelocadora.com.br'   => 'Recepção',
        'atendimento'                    => 'Recepção',
        'recepcao'                       => 'Recepção',
        'recepção'                       => 'Recepção',
        'julia'                          => 'Recepção',
        'juliana'                        => 'Recepção',
    ];

    private array $mapVendedor = [
        'matheus@aderelocadora.com.br'      => 'Matheus',
        'matheus'                           => 'Matheus',
        'ana.priscila@aderelocadora.com.br' => 'AnaPriscila',
        'ana priscila'                      => 'AnaPriscila',
        'anapriscila'                       => 'AnaPriscila',
        'ana_priscila'                      => 'AnaPriscila',
    ];

    public function handle(): int
    {
        $pathArg = (string) $this->argument('path');
        $path = $this->resolvePath($pathArg);

        if (!$path || !is_readable($path)) {
            $this->error("Arquivo não legível: {$pathArg}");
            $this->line('Tente um destes exemplos:');
            $this->line('  php artisan cotacoes:import-recepcao "public/storage/caminho/cotacoes.csv" --dry-run');
            $this->line('  php artisan cotacoes:import-recepcao "public\\storage\\caminho\\cotacoes.csv" --dry-run  (no Windows)');
            return self::FAILURE;
        }

        $this->info("Lendo: {$path}");

        $delimiter = $this->option('delimiter') ?: $this->guessDelimiter($path);

        $csv = new SplFileObject($path);
        $csv->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY);
        $csv->setCsvControl($delimiter);

        // Cabeçalho
        $headers = $csv->fgetcsv();
        if (!$headers || count($headers) < 2) {
            $this->error('Cabeçalho inválido no CSV.');
            return self::FAILURE;
        }
        $headers = array_map(fn($h) => trim((string)$h), $headers);

        $this->info('Delimitador: ' . $delimiter);
        $this->line('Colunas detectadas: ' . implode(' | ', $headers));

        $dry = (bool)$this->option('dry-run');
        $onlyWithSeller = (bool)$this->option('somente-com-vendedor');

        $inseridos = 0;
        $puladosDuplicados = 0;
        $lineno = 1;

        // índice por nome (lower)
        $usersByName = User::query()
            ->select(['id', 'name'])
            ->get()
            ->keyBy(fn($u) => mb_strtolower($u->name));

        $recepcaoGenerico = $usersByName['recepção'] ?? $usersByName['recepcao'] ?? null;
        if (!$recepcaoGenerico) {
            $this->warn('Usuário "Recepção" não encontrado. Recomendo criar via seeder antes de rodar o import.');
        }

        DB::beginTransaction();
        try {
            while (!$csv->eof()) {
                $row = $csv->fgetcsv();
                $lineno++;
                if ($row === [null] || $row === false) continue;

                $data = $this->rowToAssoc($headers, $row);

                // ===== Campos do CSV =====
                $protocolo     = $this->trimNull($data['PROTOCOLO'] ?? null);
                $pessoaStr     = $this->trimNull($data['pessoa'] ?? null);
                $nome          = $this->trimNull($data['NOME'] ?? null);
                $telefoneRaw   = $this->trimNull($data['TELEFONE'] ?? null);
                $emailOriginal = $this->trimNull($data['E-MAIL'] ?? null);
                if ($emailOriginal && preg_match('/^\*+$/', $emailOriginal)) {
                    $emailOriginal = null;
                }
                $statusCsv = $this->trimNull($data['STATUS'] ?? null);
                $obsCsv    = $this->trimNull($data['OBSERVAÇÃO'] ?? ($data['OBSERVACAO'] ?? ($data['info'] ?? null)));

                // origem
                $midiaRaw  = $this->trimNull($data['MÍDIA'] ?? $data['MIDIA'] ?? null);
                $origemCol = $this->trimNull($data['ORIGEM'] ?? null);
                $origem    = $this->normalizaOrigem($midiaRaw ?: $origemCol);

                $mensagemRaw = $this->trimNull($data['MENSAGEM'] ?? null);
                // Extrai metadados da MENSAGEM
                [$msgLivre, $tipoVeiculoMsg, $modeloMsg, $dataPrecisaMsg, $tempoLocMsg] =
                    $this->parseMensagemEstruturada($mensagemRaw);

                // Colunas auxiliares existentes em alguns arquivos
                $dataLoc       = $this->trimNull($data['DATA LOC'] ?? null);
                $tipoLocRaw    = $this->trimNull($data['TIPO LOC'] ?? null);
                $diasCol       = $this->trimNull($data['DIAS'] ?? null);
                $solicitadoEm  = $this->trimNull($data['SOLICITADO EM'] ?? null);

                $idAtendenteRaw = $this->trimNull($data['idatendente'] ?? null);
                $idVendedorRaw  = $this->trimNull($data['idvendedor'] ?? null);

                $identRaw = $this->trimNull($data['IDENTIFICAÇÃO'] ?? ($data['IDENTIFICACAO'] ?? null));
                [$cpfIdent, $cnpjIdent] = $this->extractCpfCnpjFromIdentificacao($identRaw);

                // ===== Normalizações =====
                $linhaVazia = empty($nome)
                    && empty($emailOriginal)
                    && empty($this->onlyDigits($telefoneRaw));
                if ($linhaVazia) continue;

                $pessoa = $this->mapPessoa($pessoaStr);

                [$telefone, $telefonesDetectados, $telefonePreenchidoZeros] = $this->extrairTelefonePrincipal($telefoneRaw);
                [$statusFinal, $statusDetalheFinal, $motivoRecusaFinal] = $this->mapStatusFromCsv($statusCsv, $obsCsv);


                if (!$telefone && !$emailOriginal) continue;

                $email = $emailOriginal
                    ? strtolower($emailOriginal)
                    : $this->sintetizarEmail($protocolo, $telefone ?: '0', $nome);

                [$cpf, $cnpj] = match ($pessoa) {
                    'pf'    => [$this->onlyDigits($data['CPF'] ?? null)  ?: $cpfIdent,  null],
                    'pj'    => [null, $this->onlyDigits($data['CNPJ'] ?? null) ?: $cnpjIdent],
                    default => [ // se não der pra inferir pessoa, decide por tamanho
                        (strlen((string)$cpfIdent)  === 11) ? $cpfIdent  : null,
                        (strlen((string)$cnpjIdent) === 14) ? $cnpjIdent : null,
                    ],
                };

                // tipo de venda por inferência (tempo ou "TIPO LOC")
                $tipoVenda   = $this->mapTipoVenda($tipoLocRaw);

                // Data precisa: prioriza a que veio na MENSAGEM; depois cai para coluna "DATA LOC"
                $dataPrecisa = $dataPrecisaMsg ?: $this->parseDate($dataLoc);

                // --- antes de montar o $payload ---
                $dataCsv = $this->trimNull($data['DATA'] ?? null);
                $horaCsv = $this->trimNull($data['HORA'] ?? null);
                $solicitadoEm = $this->trimNull($data['SOLICITADO EM'] ?? null);

                // 1ª prioridade: DATA + HORA do CSV
                $createdAt = null;
                if ($dataCsv || $horaCsv) {
                    $joined = trim(($dataCsv ?? '') . ' ' . ($horaCsv ?? ''));
                    $createdAt = $this->parseDateTime($joined)
                        ?? ($this->parseDate($dataCsv)?->setTimeFromTimeString($horaCsv ?: '00:00:00'));
                }

                // 2ª prioridade: SOLICITADO EM
                $createdAt ??= $this->parseDateTime($solicitadoEm);

                // 3ª prioridade: agora()
                $createdAt ??= now(config('app.timezone', 'America/Sao_Paulo'));


                // Duplicidade por protocolo
                if ($protocolo) {
                    $jaExiste = Cotacao::query()
                        ->where('canal_raw->protocolo', $protocolo)
                        ->exists();
                    if ($jaExiste) {
                        $puladosDuplicados++;
                        continue;
                    }
                }

                $recepcionistaId = $this->resolverUserPorMapa($idAtendenteRaw, $usersByName, $this->mapRecepcionista, $recepcaoGenerico?->id);
                $vendedorId      = $this->resolverUserPorMapa($idVendedorRaw,  $usersByName, $this->mapVendedor, null);

                if ($onlyWithSeller && !$vendedorId) continue;

                // ===== Pedido (tipo/modelo) =====
                // NÃO usar a coluna TIPO (é COMERCIAL/RENT A CAR/ASSINATURA)
                // Fallback opcional: se existir uma coluna "CATEGORIA" em outros CSVs
                $tipoVeiculo = $tipoVeiculoMsg ?? null;
                $modeloVeiculo = $modeloMsg ?? null;

                $tempoLocacao = $tempoLocMsg ?: $this->parseTempoLocacao($diasCol ?: $tipoLocRaw);

                // ===== Payload final =====
                $payload = [
                    'pessoa'           => $pessoa ?? 'pf',
                    'nome_razao'       => $nome ?? '—',
                    'cpf'              => $cpf,
                    'cnpj'             => $cnpj,
                    'telefone'         => $telefone,
                    'email'            => $email,
                    'origem'           => $origem,
                    'mensagem'         => $msgLivre,

                    'tipo_veiculo'     => $tipoVeiculo,
                    'modelo_veiculo'   => $modeloVeiculo,

                    'data_precisa'     => $dataPrecisa?->toDateString(),
                    'tempo_locacao'    => $tempoLocacao,
                    'tipo_venda'       => $tipoVenda,

                    'status'         => $statusFinal,               // <-- em vez de 'novo'
                    'status_detalhe' => $statusDetalheFinal,
                    'motivo_recusa'  => $motivoRecusaFinal,

                    'vendedor_id'      => $vendedorId,
                    'recepcionista_id' => $recepcionistaId,

                    'canal_raw'        => array_filter([
                        'protocolo'                 => $protocolo,
                        'solicitado_em'             => $solicitadoEm,
                        'arquivo_origem'            => basename($path),
                        'criada_em_csv' => trim(($dataCsv ?? '') . ' ' . ($horaCsv ?? '')) ?: null,

                        'mensagem_original'         => $mensagemRaw,
                        'msg_tipo'                  => $tipoVeiculoMsg,
                        'msg_modelo'                => $modeloMsg,
                        'msg_data_precisa'          => $dataPrecisaMsg?->toDateString(),
                        'msg_tempo_locacao'         => $tempoLocMsg,

                        'telefone_original'         => $telefoneRaw ?: null,
                        'telefones_detectados'      => !empty($telefonesDetectados) ? $telefonesDetectados : null,
                        'telefone_preenchido_zeros' => $telefonePreenchidoZeros ?: null,

                        'atendente_csv'             => $idAtendenteRaw ?: null,
                        'atendente_mapeado'         => $this->nomeById($recepcionistaId, $usersByName),
                        'vendedor_csv'              => $idVendedorRaw ?: null,
                        'vendedor_mapeado'          => $this->nomeById($vendedorId, $usersByName),

                        'identificacao_csv'  => $identRaw,
                        'cpf_extraido'       => $cpfIdent ?: null,
                        'cnpj_extraido'      => $cnpjIdent ?: null,

                        'midia_csv'   => $midiaRaw,
                        'origem_csv'  => $origemCol,
                    ]),
                    'observacoes'      => $this->trimNull($data['info'] ?? null),

                    'created_at'       => $createdAt,
                    'updated_at'       => $createdAt,
                ];

                if ($dry) {
                    $this->line("DRY-RUN linha {$lineno}: " . json_encode($payload, JSON_UNESCAPED_UNICODE));
                } else {
                    $model = new Cotacao($payload);
                    $model->timestamps = false;
                    $model->save();
                    $inseridos++;
                }
            }

            if ($dry) {
                DB::rollBack();
                $this->info("DRY-RUN finalizado. Simulados {$inseridos} inserções; {$puladosDuplicados} duplicados pulados.");
            } else {
                DB::commit();
                $this->info("Importação concluída. Inseridos: {$inseridos}. Duplicados pulados: {$puladosDuplicados}.");
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Erro: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    private function resolvePath(string $arg): ?string
    {
        $candidates = [];

        if (preg_match('/^([A-Za-z]:\\\\|\\\\\\\\|\\/)/', $arg)) {
            $candidates[] = $arg;
        }
        $candidates[] = base_path($arg);
        $candidates[] = base_path('public/' . $arg);
        $candidates[] = base_path('public/storage/' . $arg);
        $candidates[] = base_path('public/caminho/' . $arg);
        $candidates[] = base_path('public/storage/caminho/' . $arg);
        $candidates[] = storage_path($arg);
        $candidates[] = storage_path('app/' . $arg);

        foreach ($candidates as $p) {
            if (is_readable($p)) return realpath($p) ?: $p;
        }
        return null;
    }

    // ----------------- Helpers -----------------
    private function rowToAssoc(array $headers, array $row): array
    {
        $assoc = [];
        foreach ($headers as $i => $h) $assoc[$h] = $row[$i] ?? null;
        return $assoc;
    }

    private function trimNull(?string $v): ?string
    {
        if ($v === null) return null;
        $v = trim($v);
        return $v === '' ? null : $v;
    }

    private function onlyDigits(?string $v): ?string
    {
        if (!$v) return null;
        $digits = preg_replace('/\D+/', '', $v);
        return $digits ?: null;
    }

    // 1) Substitua parseDate por esta versão estrita
    private function parseDate(?string $v, string $prefer = 'DMY'): ?Carbon
    {
        if (!$v) return null;
        $s  = trim($v);
        $tz = config('app.timezone', 'America/Sao_Paulo');

        // ISO direto
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $s, $m)) {
            return Carbon::create((int)$m[1], (int)$m[2], (int)$m[3], 0, 0, 0, $tz);
        }

        // dd/mm/yyyy ou mm/dd/yyyy (2 ou 4 dígitos no ano)
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{2,4})$/', $s, $m)) {
            $a = (int)$m[1];
            $b = (int)$m[2];
            $y = (int)$m[3];
            if ($y < 100) $y += 2000; // 25 -> 2025

            $mk = fn($Y, $M, $D) => Carbon::create($Y, $M, $D, 0, 0, 0, $tz);

            if ($prefer === 'MDY') {
                if ($b > 12 && $a <= 12) return $mk($y, $a, $b); // m/d
                if ($a > 12 && $b <= 12) return $mk($y, $b, $a); // d/m
                return $mk($y, $a, $b);                           // ambos <=12 -> assume m/d
            } else { // DMY
                if ($a > 12 && $b <= 12) return $mk($y, $b, $a); // d/m
                if ($b > 12 && $a <= 12) return $mk($y, $a, $b); // m/d
                return $mk($y, $b, $a);                           // ambos <=12 -> assume d/m
            }
        }

        return null;
    }


    private function parseDateTime(?string $v): ?Carbon
    {
        if (!$v) return null;
        $v = trim($v);
        foreach (['d/m/Y H:i:s', 'd/m/Y H:i', 'd/m/y H:i:s', 'Y-m-d H:i:s', 'm/d/Y H:i:s', 'm/d/Y H:i'] as $fmt) {
            try {
                $dt = Carbon::createFromFormat($fmt, $v, config('app.timezone', 'America/Sao_Paulo'));
                if ($dt !== false) return $dt;
            } catch (\Throwable) {
            }
        }
        $d = $this->parseDate($v);
        return $d?->startOfDay();
    }

    private function mapPessoa(?string $pessoa): ?string
    {
        if (!$pessoa) return null;
        $pessoa = mb_strtolower($pessoa);
        if (str_contains($pessoa, 'jur')) return 'pj';
        if (str_contains($pessoa, 'fis')) return 'pf';
        return null;
    }

    private function mapTipoVenda(?string $tipoLoc): ?string
    {
        if (!$tipoLoc) return null;
        $s = mb_strtolower($tipoLoc);
        if (str_contains($s, 'di') || str_contains($s, 'dia')) return 'diario';
        if (str_contains($s, 'men')) return 'mensal';
        if (str_contains($s, 'ass')) return 'assinatura';
        return null;
    }

    private function guessDelimiter(string $path): string
    {
        $h = fopen($path, 'r');
        $line = $h ? (fgets($h) ?: '') : '';
        if ($h) fclose($h);
        $comma = substr_count($line, ',');
        $semi  = substr_count($line, ';');
        return $semi > $comma ? ';' : ',';
    }

    private function resolverUserPorMapa(?string $raw, \Illuminate\Support\Collection $usersByName, array $map, ?int $fallbackId): ?int
    {
        $rawNorm = mb_strtolower(trim((string)$raw));

        if ($rawNorm !== '' && isset($map[$rawNorm])) {
            $nomeDestino = mb_strtolower($map[$rawNorm]);
            return $usersByName[$nomeDestino]->id ?? $fallbackId;
        }

        foreach ($map as $key => $nomeDestino) {
            if ($key !== '' && str_contains($rawNorm, $key)) {
                $nd = mb_strtolower($nomeDestino);
                return $usersByName[$nd]->id ?? $fallbackId;
            }
        }

        if ($rawNorm !== '' && isset($usersByName[$rawNorm])) {
            return $usersByName[$rawNorm]->id;
        }

        return $fallbackId;
    }

    private function nomeById(?int $id, \Illuminate\Support\Collection $usersByName): ?string
    {
        if ($id === null) return null;
        foreach ($usersByName as $k => $user) {
            if ((int)$user->id === (int)$id) return $user->name;
        }
        return null;
    }

    private function sintetizarEmail(?string $protocolo, ?string $telefone, ?string $nome): string
    {
        $slug = fn(string $s) => strtolower(
            preg_replace('/[^a-z0-9]+/i', '-', iconv('UTF-8', 'ASCII//TRANSLIT', $s))
        );

        $base = 'sem-email';
        if ($protocolo) {
            $base .= '+' . preg_replace('/\D+/', '', $protocolo);
        } elseif ($telefone) {
            $base .= '+' . preg_replace('/\D+/', '', $telefone);
        } elseif ($nome) {
            $base .= '+' . trim($slug($nome), '-');
        }

        return $base . '@aderelocadora.local';
    }

    private function extrairTelefonePrincipal(?string $raw): array
    {
        $raw = (string)($raw ?? '');
        preg_match_all('/\d{8,13}/', $raw, $m);
        $todos = $m[0] ?? [];

        if (empty($todos)) {
            $juntado = preg_replace('/\D+/', '', $raw);
            if ($juntado !== '') $todos = [$juntado];
        }

        $preencheuZeros = false;

        $todos = array_map(function ($n) use (&$preencheuZeros) {
            if (strlen($n) > 0 && strlen($n) < 10) {
                $preencheuZeros = true;
                return str_pad($n, 10, '0', STR_PAD_LEFT);
            }
            return $n;
        }, $todos);

        $principal = null;
        foreach ($todos as $n) {
            if (strlen($n) === 11) {
                $principal = $n;
                break;
            }
        }
        if (!$principal) {
            foreach ($todos as $n) {
                if (strlen($n) === 10) {
                    $principal = $n;
                    break;
                }
            }
        }
        if (!$principal) $principal = $todos[0] ?? null;

        if ($principal && strlen($principal) > 20) {
            $principal = substr($principal, 0, 20);
        }

        return [$principal, $todos, $preencheuZeros];
    }

    private function parseDateFlex(?string $solicitadoEm, ?string $data, ?string $hora): ?Carbon
    {
        $tz = config('app.timezone', 'America/Sao_Paulo');
        $try = [];

        if ($solicitadoEm) {
            $try[] = [$solicitadoEm, [
                'd/m/Y H:i:s',
                'd/m/Y H:i',
                'd/m/y H:i:s',
                'Y-m-d H:i:s',
                'Y-m-d\TH:i:sP',
                'm/d/Y H:i:s',
                'm/d/Y H:i'
            ]];
        }

        if ($data && $hora) {
            $try[] = ["{$data} {$hora}", ['d/m/Y H:i:s', 'd/m/Y H:i', 'Y-m-d H:i:s', 'm/d/Y H:i:s', 'm/d/Y H:i']];
        }
        if ($data && !$hora) {
            $try[] = [$data, ['d/m/Y', 'd/m/y', 'Y-m-d', 'm/d/Y', 'm/d/y']];
        }

        foreach ($try as [$value, $fmts]) {
            foreach ($fmts as $fmt) {
                try {
                    $dt = Carbon::createFromFormat($fmt, trim($value), $tz);
                    if ($dt !== false) return $dt;
                } catch (\Throwable) {
                }
            }
        }
        return null;
    }

    /**
     * Extrai campos estruturados da coluna MENSAGEM e retorna:
     * [mensagemLivre, tipo, modelo, dataPrecisa(Carbon|null), tempoLocacao]
     */
    private function parseMensagemEstruturada(?string $raw): array
    {
        $raw = $this->trimNull($raw);
        if (!$raw) return [null, null, null, null, null];

        $norm = preg_replace('/\s+/', ' ', $raw);
        $norm = preg_replace('/\s*\|\s*/', ' | ', $norm);

        $tipoBruto = $dataBruta = $tempoBruto = null;

        if (preg_match('/tipo\s*de\s*ve[ií]culo\s*:\s*([^|]+)/iu', $norm, $m)) {
            $tipoBruto = trim($m[1]);
        }
        if (preg_match('/data\s*em\s*que\s*precisa\s*:\s*([^|]+)/iu', $norm, $m)) {
            $dataBruta = trim($m[1]);
        }
        if (preg_match('/tempo\s*de\s*loca[cç][aã]o\s*:\s*([^|]+)/iu', $norm, $m)) {
            $tempoBruto = trim($m[1]);
        }

        [$tipo, $modelo] = $this->splitTipoModelo($tipoBruto);
        $dataPrecisa = $this->parseDate($dataBruta, 'MDY');

        // remove trechos estruturados para sobrar só o texto livre
        $rest = $norm;
        $rest = preg_replace('/\|\s*tipo\s*de\s*ve[ií]culo\s*:\s*[^|]+/iu', '', $rest);
        $rest = preg_replace('/\|\s*data\s*em\s*que\s*precisa\s*:\s*[^|]+/iu', '', $rest);
        $rest = preg_replace('/\|\s*tempo\s*de\s*loca[cç][aã]o\s*:\s*[^|]+/iu', '', $rest);
        $rest = trim(trim($rest, ' |'));
        $mensagemLivre = $rest !== '' ? $rest : null;

        return [$mensagemLivre, $tipo, $modelo, $dataPrecisa, $tempoBruto];
    }

    /** Converte "Hatch Onix" / "SUV Duster" etc. em [tipo, modelo] */
    private function splitTipoModelo(?string $s): array
    {
        if (!$s) return [null, null];
        $sNorm = trim($s);

        $tipos = [
            'HATCH' => 'Hatch',
            'SUV' => 'SUV',
            'SEDAN' => 'Sedan',
            'MINIVAN' => 'MiniVan',
            'CAMINHONETE PEQUENA' => 'Caminhonete Pequena',
            'CAMINHONETE PESADA' => 'Caminhonete Pesada',
            'ELÉTRICO' => 'Elétrico',
            'ELETRICO' => 'Elétrico',
            'OUTRO' => 'Outro',
        ];

        $upper = mb_strtoupper($sNorm);
        foreach ($tipos as $needle => $label) {
            if (str_starts_with($upper, $needle)) {
                $resto = trim(mb_substr($sNorm, mb_strlen($needle)));
                return [$label, $this->normalizeModelo($resto)];
            }
        }
        foreach ($tipos as $needle => $label) {
            if (str_contains($upper, $needle)) {
                $resto = trim(str_ireplace($needle, '', $sNorm));
                return [$label, $this->normalizeModelo($resto)];
            }
        }
        return [null, $this->normalizeModelo($sNorm)];
    }

    /** Mapeia alguns modelos comuns */
    private function normalizeModelo(?string $s): ?string
    {
        if (!$s) return null;
        $l = mb_strtolower($s);
        $map = [
            'onix' => 'Onix',
            'c3 aircross' => 'C3 Aircross',
            'c3 live' => 'C3',
            'c3' => 'C3',
            'kwid' => 'Kwid',
            'logan' => 'Logan',
            'spin' => 'Spin',
            'duster' => 'Duster',
            'fastback' => 'Fastback',
            'strada' => 'Strada',
        ];
        foreach ($map as $k => $v) {
            if (str_contains($l, $k)) return $v;
        }
        return null;
    }

    private function parseTempoLocacao(?string $v): ?string
    {
        if (!$v) return null;
        $s = trim($v);
        if ($s === '') return null;

        // se for um tipo e não duração, ignora
        if (preg_match('/ASSINATURA|RENT\s*A\s*CAR|MOTORISTA|APLICATIVO/i', $s)) {
            return null;
        }

        // pega "15 dias", "1 mes/mês", "2 anos", "1 semana" etc.
        if (preg_match('/(\d+)\s*(dia|dias|m[eê]s|mes|meses|ano|anos|semana|semanas)/iu', $s, $m)) {
            $num = $m[1];
            $unit = mb_strtolower($m[2]);

            // normaliza unidade
            $map = [
                'dia' => 'DIA',
                'dias' => 'DIAS',
                'mês' => 'MÊS',
                'mes' => 'MÊS',
                'mêses' => 'MESES',
                'meses' => 'MESES',
                'ano' => 'ANO',
                'anos' => 'ANOS',
                'semana' => 'SEMANA',
                'semanas' => 'SEMANAS',
            ];
            $unitOut = $map[$unit] ?? mb_strtoupper($unit);

            return $num . ' ' . $unitOut;
        }

        return null;
    }

    private function mapStatusFromCsv(?string $valor, ?string $observacao = null): array
    {
        $v  = mb_strtoupper(trim((string)$valor));
        $ob = mb_strtoupper(trim((string)$observacao));

        if ($v === '') return ['novo', null, null];

        // Aprovação / conversão
        if (str_contains($v, 'APROV'))                    return ['aprovada', null, null];
        if (str_contains($v, 'CONTRATO FECHADO') || str_contains($v, 'CONVERT'))
            return ['convertido', null, null];

        // Em atendimento
        if (str_contains($v, 'ATEND'))                    return ['em_atendimento', 'Em contato', null];

        // Negociação
        if (
            str_contains($v, 'NEGOC') || str_contains($v, 'ANÁLISE') || str_contains($v, 'ANALISE')
            || str_contains($ob, 'VALOR') || str_contains($ob, 'PREÇO') || str_contains($ob, 'PRECO')
        ) {
            return ['negociacao', 'Análise de valores', null];
        }

        // Recusado — casos específicos primeiro
        if (str_contains($v, 'SEM CONTATO') || str_contains($ob, 'SEM CONTATO') || str_contains($ob, 'SEM RESPOSTA'))
            return ['recusado', 'Cliente sem resposta', 'Cliente sem resposta'];

        if (str_contains($v, 'MOTORISTA') || str_contains($ob, 'MOTORISTA'))
            return ['recusado', 'Motorista de Aplicativo', 'Motorista de Aplicativo'];

        if (str_contains($v, 'CANCEL'))
            return ['recusado', 'Outro', 'Cancelou'];

        if (str_contains($v, 'NEGADO') || str_contains($v, 'RECUS') || str_contains($v, 'REPROV')) {
            if (str_contains($ob, 'DOC'))    return ['recusado', 'Falta de documentação', 'Falta de documentação'];
            if (str_contains($ob, 'ESTADO')) return ['recusado', 'Cliente mora em outro estado', 'Cliente mora em outro estado'];
            return ['recusado', 'Outro', ($observacao ?: null)];
        }

        // fallback
        return ['novo', null, null];
    }

    private function extractCpfCnpjFromIdentificacao(?string $raw): array
    {
        $s = (string)$raw;
        if ($s === '' || str_contains($s, '*')) return [null, null];

        // pega só dígitos
        $digits = preg_replace('/\D+/', '', $s) ?: '';

        // alguns registros podem ter lixo junto; preferimos o primeiro match “pleno”
        if (preg_match('/\d{14}/', $digits, $m14)) {
            $cnpj = substr($m14[0], 0, 14);
        } else {
            $cnpj = (strlen($digits) === 14) ? $digits : null;
        }

        if (preg_match('/\d{11}/', $digits, $m11)) {
            $cpf = substr($m11[0], 0, 11);
        } else {
            $cpf = (strlen($digits) === 11) ? $digits : null;
        }

        // se vier um CNPJ (>=14), não devolvemos CPF “parcial”
        if ($cnpj) $cpf = null;

        return [$cpf, $cnpj];
    }

    private function normalizaOrigem(?string $s): ?string
    {
        if (!$s) return null;
        $u = mb_strtolower(trim($s));

        // mapeamentos e sinônimos
        $map = [
            'meta'       => 'META ADS',
            'facebook'   => 'META ADS',
            'instagram'  => 'META ADS',

            'google'     => 'GOOGLE',

            'telefone'   => 'TELEFONE',
            'phone'      => 'TELEFONE',
            'ligação'    => 'TELEFONE',
            'ligacao'    => 'TELEFONE',

            'whatsapp'   => 'WHATSAPP',

            'fachada'    => 'FACHADA',

            'indicação'  => 'INDICAÇÃO',
            'indicacao'  => 'INDICAÇÃO',
            'indicação ' => 'INDICAÇÃO',

            'internet'   => 'INTERNET',
            'site'       => 'INTERNET',
        ];

        foreach ($map as $needle => $label) {
            if (str_contains($u, $needle)) {
                return $label;
            }
        }

        // fallback bonitinho caso apareça algo fora do mapa
        return mb_strtoupper($s) === 'META ADS' ? 'META ADS' : ucfirst($s);
    }
}
