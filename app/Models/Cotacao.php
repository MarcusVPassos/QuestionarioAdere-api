<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Cotacao extends Model
{
    protected $table = 'cotacoes';

    protected $fillable = [
        'pessoa',
        'nome_razao',
        'cpf',
        'cnpj',
        'telefone',
        'email',
        'origem',
        'mensagem',
        'tipo_veiculo',
        'modelo_veiculo',
        'data_precisa',
        'tempo_locacao',
        'status',
        'tipo_venda',
        'status_detalhe',
        'motivo_recusa',
        'vendedor_id',
        'recepcionista_id',
        'canal_raw',
        'observacoes',
        'created_at',
    ];

    protected $casts = [
        'data_precisa' => 'date:Y-m-d',
        'canal_raw' => 'array',
        'created_at'   => 'datetime',
        'updated_at'   => 'datetime',
    ];

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'vendedor_id');
    }
    public function recepcionista(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recepcionista_id');
    }

    public function questionario()
    {
        return $this->hasOne(Questionario::class);
    }
}
