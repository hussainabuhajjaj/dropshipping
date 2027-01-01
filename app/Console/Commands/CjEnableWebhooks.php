<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Http\Controllers\Webhooks\CJWebhookController;
use App\Infrastructure\Fulfillment\Clients\CJDropshippingClient;
use Illuminate\Console\Command;

class CjEnableWebhooks extends Command
{
    protected $signature = 'cj:webhooks-enable';

    protected $description = 'Ask CJ to send order and delivery updates to this site';

    public function handle(CJDropshippingClient $cj): int
    {
        $topic = ['type' => 'ENABLE', 'callbackUrls' => [CJWebhookController::callbackUrl()]];
        $cj->setWebhook(['order' => $topic, 'logistics' => $topic]);
        $this->info('CJ order and delivery updates are on.');

        return self::SUCCESS;
    }
}
