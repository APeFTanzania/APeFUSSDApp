<?php

namespace App\Jobs;

use App\Http\Controllers\USSDController;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CreateNewAccount implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $payload;

    /**
     * Create a new job instance.
     */
    public function __construct($payload)
    {
        //
        $this->payload = $payload;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        //
        Log::info("Running JGD background job...");

        // Call your service
        $service = new USSDController();
        $response = $service->sendToJGD('createAccount', $this->payload);

        Log::info("JGD background job finished: " . json_encode($response));
    }
}
