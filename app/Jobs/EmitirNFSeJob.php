<?php

namespace App\Jobs;

use App\Models\Nfse;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class EmitirNFSeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly Nfse $nfse) {}

    public function handle(\App\Services\Asaas\Invoices $invoices): void
    {
        $invoices->submit($this->nfse->fresh());
    }
}
