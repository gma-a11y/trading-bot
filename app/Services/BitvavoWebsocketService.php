<?php

namespace App\Services;

use Ratchet\Client\WebSocket;
use Ratchet\Client\Connector;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use Illuminate\Support\Facades\Log;

class BitvavoWebsocketService
{
    private const WS_URL = 'wss://ws.bitvavo.com/v2/';
    private const RECONNECT_DELAY_MIN = 1;
    private const RECONNECT_DELAY_MAX = 60;

    private LoopInterface $loop;
    private ?WebSocket $connection = null;
    private array $subscriptions = [];
    private array $messageHandlers = [];
    private int $reconnectDelay = self::RECONNECT_DELAY_MIN;
    private bool $running = false;
    private int $reconnectAttempts = 0;

    public function __construct()
    {
        $this->loop = Loop::get();
    }

    public function onMessage(callable $handler): static
    {
        $this->messageHandlers[] = $handler;
        return $this;
    }

    public function subscribeTrades(array $markets): static
    {
        $this->subscriptions[] = [
            'action' => 'subscribe',
            'channels' => [
                ['name' => 'trades', 'markets' => $markets],
            ],
        ];
        return $this;
    }

    public function subscribeTicker(array $markets): static
    {
        $this->subscriptions[] = [
            'action' => 'subscribe',
            'channels' => [
                ['name' => 'ticker', 'markets' => $markets],
            ],
        ];
        return $this;
    }

    public function subscribeCandles(array $markets, string $interval = '1m'): static
    {
        $this->subscriptions[] = [
            'action' => 'subscribe',
            'channels' => [
                ['name' => 'candles', 'markets' => $markets, 'interval' => [$interval]],
            ],
        ];
        return $this;
    }

    public function connect(): void
    {
        $this->running = true;
        $this->attemptConnect();
        $this->loop->run();
    }

    private function attemptConnect(): void
    {
        $connector = new Connector($this->loop);

        Log::info('[WS] Connecting to Bitvavo...', ['attempt' => $this->reconnectAttempts + 1]);

        $connector(self::WS_URL)->then(
            function (WebSocket $conn) {
                $this->onConnected($conn);
            },
            function (\Exception $e) {
                Log::error('[WS] Connection failed', ['error' => $e->getMessage()]);
                $this->scheduleReconnect();
            }
        );
    }

    private function onConnected(WebSocket $conn): void
    {
        $this->connection = $conn;
        $this->reconnectDelay = self::RECONNECT_DELAY_MIN;
        $this->reconnectAttempts = 0;

        Log::info('[WS] Connected to Bitvavo');

        foreach ($this->subscriptions as $subscription) {
            $conn->send(json_encode($subscription));
            Log::info('[WS] Subscribed', ['channel' => $subscription['channels'][0]['name'] ?? 'unknown']);
        }

        $conn->on('message', function ($rawMessage) {
            $data = json_decode((string) $rawMessage, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                Log::warning('[WS] Invalid JSON received');
                return;
            }

            foreach ($this->messageHandlers as $handler) {
                $handler($data);
            }
        });

        $conn->on('close', function ($code, $reason) {
            Log::warning('[WS] Connection closed', ['code' => $code, 'reason' => $reason]);
            $this->connection = null;

            if ($this->running) {
                $this->scheduleReconnect();
            }
        });

        $conn->on('error', function (\Exception $e) {
            Log::error('[WS] WebSocket error', ['error' => $e->getMessage()]);
        });
    }

    private function scheduleReconnect(): void
    {
        $this->reconnectAttempts++;
        $delay = min($this->reconnectDelay * pow(2, min($this->reconnectAttempts - 1, 5)), self::RECONNECT_DELAY_MAX);

        Log::info('[WS] Reconnecting', ['in_seconds' => $delay, 'attempt' => $this->reconnectAttempts]);

        $this->loop->addTimer($delay, function () {
            $this->attemptConnect();
        });
    }

    public function disconnect(): void
    {
        $this->running = false;
        $this->connection?->close();
        $this->loop->stop();
    }

    public function getLoop(): LoopInterface
    {
        return $this->loop;
    }
}
