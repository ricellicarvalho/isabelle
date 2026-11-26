<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

class Client extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'tipo_pessoa',
        'cnpj_cpf',
        'razao_social',
        'nome_fantasia',
        'inscricao_estadual',
        'inscricao_municipal',
        'endereco',
        'numero',
        'complemento',
        'bairro',
        'cidade',
        'uf',
        'cep',
        'telefone',
        'email',
        'contato_nome',
        'contato_telefone',
        'contato_financeiro_nome',
        'contato_financeiro_email',
        'telefones',
        'nr1_status',
        'nr1_checklist',
        'portal_user_id',
        'portal_last_generated_password',
        'portal_financeiro_user_id',
        'portal_financeiro_last_generated_password',
        'status',
        'observacoes',
        'cadastro_token',
        'cadastro_token_expira_em',
        'cadastro_preenchido',
        'municipio_ibge',
        'iss_substituto_gurupi',
        'iss_retido_historico',
        'created_by',
        'deleted_by',
    ];

    protected function casts(): array
    {
        return [
            'iss_substituto_gurupi' => 'boolean',
            'iss_retido_historico' => 'boolean',
            'nr1_checklist' => 'array',
            'telefones' => 'array',
            'cadastro_token_expira_em' => 'datetime',
            'cadastro_preenchido' => 'boolean',
        ];
    }

    public function issRetentionHint(): string
    {
        $status = match ($this->iss_substituto_gurupi) {
            true => 'Marcado como substituto tributário de ISS em Gurupi.',
            false => 'Marcado como não substituto tributário de ISS em Gurupi.',
            null => 'Condição de substituto tributário de ISS em Gurupi ainda não confirmada.',
        };

        if ($this->iss_retido_historico) {
            $status .= ' Há registro histórico de ISS retido para este CNPJ.';
        }

        return $status;
    }

    protected function razaoSocial(): Attribute
    {
        return Attribute::make(set: fn (?string $value): ?string => $value === null ? null : trim($value));
    }

    protected function portalLastGeneratedPassword(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): ?string => $this->decryptStoredPassword($value),
            set: fn (?string $value): ?string => $this->encryptStoredPassword($value),
        );
    }

    protected function portalFinanceiroLastGeneratedPassword(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): ?string => $this->decryptStoredPassword($value),
            set: fn (?string $value): ?string => $this->encryptStoredPassword($value),
        );
    }

    private function decryptStoredPassword(?string $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }
    }

    private function encryptStoredPassword(?string $value): ?string
    {
        return filled($value) ? Crypt::encryptString($value) : null;
    }

    /**
     * RN07 — Retorna se todas as 5 etapas NR-1 estão concluídas.
     */
    public function nr1ChecklistCompleto(): bool
    {
        $checklist = $this->nr1_checklist ?? [];
        $etapas = ['etapa1', 'etapa2', 'etapa3', 'etapa4', 'etapa5'];

        foreach ($etapas as $etapa) {
            if (empty($checklist[$etapa])) {
                return false;
            }
        }

        return true;
    }

    /**
     * RN07 — Percentual de conclusão do checklist NR-1 (0-100).
     */
    public function nr1ChecklistProgresso(): int
    {
        $checklist = $this->nr1_checklist ?? [];
        $etapas = ['etapa1', 'etapa2', 'etapa3', 'etapa4', 'etapa5'];
        $concluidos = count(array_filter($etapas, fn ($e) => ! empty($checklist[$e])));

        return (int) round(($concluidos / count($etapas)) * 100);
    }

    public function portalUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'portal_user_id');
    }

    public function portalFinanceiroUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'portal_financeiro_user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }

    public function nr1Cycles(): HasMany
    {
        return $this->hasMany(Nr1Cycle::class)->orderByDesc('reference_year');
    }

    public function latestNr1Cycle(): ?Nr1Cycle
    {
        return $this->nr1Cycles()->latest('reference_year')->latest('id')->first();
    }

    public function receivables(): HasMany
    {
        return $this->hasMany(Receivable::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    public function clientDocuments(): HasMany
    {
        return $this->hasMany(ClientDocument::class);
    }

    public function colaboradores(): HasMany
    {
        return $this->hasMany(Colaborador::class);
    }

    public function cadastroTokenValido(): bool
    {
        return filled($this->cadastro_token)
            && (! $this->cadastro_token_expira_em || $this->cadastro_token_expira_em->isFuture());
    }
}
