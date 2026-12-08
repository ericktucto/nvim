<?php

declare(strict_types=1);

namespace Stix\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Lib\Streaming\MessageAccumulator;
use Anthropic\Messages\RawContentBlockDeltaEvent;
use Anthropic\Messages\TextDelta;

/**
 * Explica un plugin con Claude Haiku, en streaming.
 *
 * Las credenciales las resuelve el SDK: ANTHROPIC_API_KEY o el perfil de
 * `ant auth login`. El cliente se crea recién al pedir una explicación.
 */
final readonly class ClaudeExplainer implements Explainer
{
    public const string MODEL = 'claude-haiku-5-5';

    /**
     * @param \Closure(): Client $clientFactory
     */
    public function __construct(private \Closure $clientFactory)
    {
    }

    public function model(): string
    {
        return self::MODEL;
    }

    /**
     * @return \Generator<int, string>
     */
    public function explain(ExplainRequest $request): \Generator
    {
        try {
            $stream = ($this->clientFactory)()->messages->createStream(
                maxTokens: 16000,
                messages: [['role' => 'user', 'content' => PromptBuilder::user($request)]],
                model: self::MODEL,
                // resumir un README es una tarea simple; Haiku 5.5 usa "medium" por defecto
                outputConfig: ['effort' => 'low'],
                system: PromptBuilder::system(),
            );

            $accumulator = MessageAccumulator::forMessages();
            foreach ($stream as $event) {
                $accumulator->accumulate($event);
                if ($event instanceof RawContentBlockDeltaEvent && $event->delta instanceof TextDelta) {
                    yield $event->delta->text;
                }
            }

            $stopReason = $accumulator->message()->stopReason;
        } catch (AuthenticationException $e) {
            throw new ExplainerException('Claude no aceptó las credenciales (o no hay). Ejecuta `ant auth login` o define ANTHROPIC_API_KEY.', previous: $e);
        } catch (PermissionDeniedException $e) {
            throw new ExplainerException('Tu cuenta de la API no tiene permiso para usar ' . self::MODEL . ': ' . $e->getMessage(), previous: $e);
        } catch (RateLimitException $e) {
            throw new ExplainerException('Llegaste al límite de uso de la API; intenta de nuevo en un momento.', previous: $e);
        } catch (APIConnectionException $e) {
            throw new ExplainerException('No se pudo conectar con la API de Claude: ' . $e->getMessage(), previous: $e);
        } catch (APIStatusException $e) {
            throw new ExplainerException('La API de Claude respondió con un error: ' . $e->getMessage(), previous: $e);
        } catch (AnthropicException $e) {
            throw new ExplainerException('Error del SDK de Anthropic: ' . $e->getMessage(), previous: $e);
        }

        // Haiku 5.5 no tiene fallback del lado del servidor: un rechazo llega como stop_reason
        if ($stopReason === 'refusal') {
            throw new ExplainerException('Claude no quiso responder esta consulta (refusal).');
        }

        if ($stopReason === 'max_tokens') {
            yield "\n\n[la respuesta se cortó por largo]";
        }
    }
}
