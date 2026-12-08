<?php

declare(strict_types=1);

namespace Stix\Concurrency;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Ejecuta procesos en paralelo con un máximo de $concurrency a la vez.
 *
 * Usa Process::start() (no bloquea) y consulta isRunning() en un bucle.
 * Cada consulta también vacía los pipes de stdout/stderr, así que un
 * proceso con mucha salida no se queda bloqueado.
 */
final class ProcessPool
{
    /** @var array<string, Process> */
    private array $queue = [];

    /** @var array<string, Process> */
    private array $running = [];

    private bool $stopping = false;

    public function __construct(private readonly int $concurrency)
    {
        if ($concurrency < 1) {
            throw new \InvalidArgumentException('concurrency debe ser >= 1');
        }
    }

    public function add(string $key, Process $process): void
    {
        if (isset($this->queue[$key]) || isset($this->running[$key])) {
            throw new \InvalidArgumentException("clave duplicada en el pool: {$key}");
        }

        $this->queue[$key] = $process;
    }

    /**
     * Corre todo lo encolado y vuelve cuando terminó el último proceso.
     *
     * @param null|callable(string, Process, ?\Throwable): void $onFinish
     *        se llama al terminar cada proceso; el tercer argumento trae la
     *        excepción si el proceso no pudo arrancar o si se pasó de su timeout
     *        (en ese caso ya quedó detenido)
     */
    public function run(?callable $onFinish = null, int $pollMicroseconds = 10_000): void
    {
        $this->stopping = false;

        while ($this->queue !== [] || $this->running !== []) {
            while (count($this->running) < $this->concurrency && $this->queue !== []) {
                $key = array_key_first($this->queue);
                $process = $this->queue[$key];
                unset($this->queue[$key]);

                try {
                    $process->start();
                } catch (\Throwable $e) {
                    // (string): PHP convierte claves como "0" en int
                    $onFinish !== null && $onFinish((string) $key, $process, $e);
                    continue;
                }

                $this->running[$key] = $process;
            }

            foreach ($this->running as $key => $process) {
                // stop() pudo vaciar el pool desde un callback anterior de este mismo foreach
                // (o desde un handler de señal): no avisar de procesos que se mataron
                if ($this->isStopping()) {
                    break;
                }

                try {
                    // isRunning() no revisa el timeout: sin esto un proceso colgado nunca termina
                    $process->checkTimeout();
                } catch (ProcessTimedOutException $e) {
                    unset($this->running[$key]);
                    $onFinish !== null && $onFinish((string) $key, $process, $e);
                    continue;
                }

                if (!$process->isRunning()) {
                    unset($this->running[$key]);
                    $onFinish !== null && $onFinish((string) $key, $process, null);
                }
            }

            if ($this->running !== []) {
                usleep($pollMicroseconds);
            }
        }
    }

    /**
     * Se lee con un método y no con la propiedad directa porque cambia por
     * reentrada: stop() se llama desde $onFinish o desde un handler de señal
     * mientras run() está en marcha.
     */
    private function isStopping(): bool
    {
        return $this->stopping;
    }

    /**
     * Detiene lo que esté corriendo y vacía la cola.
     *
     * @return list<string> claves que estaban corriendo o en cola
     */
    public function stop(): array
    {
        $this->stopping = true;
        $keys = [...array_keys($this->running), ...array_keys($this->queue)];

        foreach ($this->running as $process) {
            $process->stop(0);
        }

        $this->running = [];
        $this->queue = [];

        return array_map('strval', $keys);
    }
}
