<?php

declare(strict_types=1);

namespace Initred\Langfuse\LaravelAi;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Initred\Langfuse\Config\LangfuseConfig;
use Initred\Langfuse\Contracts\LangfuseClientInterface;
use Initred\Langfuse\Contracts\PromptInterface;
use Initred\Langfuse\Dto\GenerationBody;
use Initred\Langfuse\Dto\SpanBody;
use Initred\Langfuse\Dto\TraceBody;
use Initred\Langfuse\Dto\Usage;
use Initred\Langfuse\Enums\ObservationLevel;
use Initred\Langfuse\Enums\ObservationType;
use Initred\Langfuse\Objects\LangfuseSpan;
use Initred\Langfuse\Objects\LangfuseTrace;
use Initred\Langfuse\Objects\NullLangfuseTrace;
use Initred\Langfuse\Prompt\CurrentPromptRegistry;
use Laravel\Ai\Agents\ConversationTitleAgent;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\AgentStreamed;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Exceptions\StreamErrorException;
use Laravel\Ai\Responses\Data\TextUsage;

class LaravelAiSubscriber
{
    /** @var array<string, float> */
    private array $startTimes = [];

    /** @var array<string, LangfuseTrace> */
    private array $traces = [];

    /** @var array<string, true> Invocations whose trace this subscriber created itself. */
    private array $ownedInvocations = [];

    /** @var array<string, LangfuseSpan> */
    private array $toolSpans = [];

    /** @var array<string, float> */
    private array $toolStartTimes = [];

    /** @var array<string, PromptInterface> */
    private array $managedPrompts = [];

    public function __construct(
        private readonly LangfuseClientInterface $langfuse,
        private readonly LangfuseConfig $config,
        private readonly CurrentPromptRegistry $prompts = new CurrentPromptRegistry,
    ) {}

    public function handlePromptingAgent(PromptingAgent $event): void
    {
        $this->startTimes[$event->invocationId] = microtime(true);

        // Capture the prompt resolved before this invocation right away, so prompts
        // resolved by tools or nested agents during the run cannot replace it.
        $managedPrompt = $this->prompts->consume();

        if ($managedPrompt !== null) {
            $this->managedPrompts[$event->invocationId] = $managedPrompt;
        }

        $this->resolveTrace($event->invocationId, fn (): TraceBody => $this->traceBodyFor($event));
    }

    public function handleAgentPrompted(AgentPrompted $event): void
    {
        $startTime = $this->startTimes[$event->invocationId] ?? microtime(true);
        $endTime = microtime(true);

        $trace = $this->resolveTrace($event->invocationId, fn (): TraceBody => $this->traceBodyFor($event));

        $this->recordGeneration($trace, $event, $startTime, $endTime);
        $this->completeTrace($trace, $event);

        unset($this->startTimes[$event->invocationId], $this->managedPrompts[$event->invocationId]);
    }

    /**
     * A run that failed for good still gets its generation, marked as an error, and
     * the trace this subscriber created is ended. Otherwise it would stay the current
     * trace, and the next run in a long-lived process (Octane, a queue worker) would
     * be recorded on it. laravel/ai sends no `AgentFailed` while a failover provider
     * may still retry the run.
     *
     * Since laravel/ai 1.4.3 a stream that fails carries the usage the provider
     * reported before it failed. Those tokens are billed, so they are recorded on the
     * generation. Earlier releases have no such property, hence the null coalescing.
     */
    public function handleAgentFailed(AgentFailed $event): void
    {
        $startTime = $this->startTimes[$event->invocationId] ?? microtime(true);

        $trace = $this->resolveTrace($event->invocationId, fn (): TraceBody => $this->traceBodyFor($event));

        $body = $this->generationBodyFor($event, $event->prompt->model, $startTime);

        $usage = $event->exception instanceof StreamErrorException
            ? $event->exception->error->usage ?? null
            : null;

        $trace->generation($body)->end(
            endTime: $this->formatTime(microtime(true)),
            statusMessage: $event->exception->getMessage(),
            level: ObservationLevel::ERROR,
            usage: $usage === null ? null : $this->mapUsage($usage),
        );

        if (isset($this->ownedInvocations[$event->invocationId])) {
            $trace->update(new TraceBody(metadata: ['error' => $event->exception->getMessage()]));
            $trace->end();

            $this->langfuse->setCurrentTrace(new NullLangfuseTrace);
        }

        unset(
            $this->startTimes[$event->invocationId],
            $this->managedPrompts[$event->invocationId],
            $this->traces[$event->invocationId],
            $this->ownedInvocations[$event->invocationId],
        );
    }

    /**
     * A generation is named after its model, except the one laravel/ai runs to title
     * a new conversation: it lands on the same trace as the run it titles, with the
     * same input, so it is named `conversation-title` to tell the two apart. The
     * agent class is kept in the metadata of every generation.
     */
    private function generationBodyFor(AgentPrompted|AgentFailed $event, string $model, float $startTime): GenerationBody
    {
        $agent = $event->prompt->agent;

        $body = new GenerationBody(
            name: $agent instanceof ConversationTitleAgent ? 'conversation-title' : $model,
            model: $model,
            input: $event->prompt->prompt,
            startTime: $this->formatTime($startTime),
            metadata: ['agent' => $agent::class],
        );

        return $body->withPrompt($this->managedPrompts[$event->invocationId] ?? null);
    }

    private function recordGeneration(LangfuseTrace $trace, AgentPrompted $event, float $startTime, float $endTime): void
    {
        $response = $event->response;
        $model = $response->meta->model ?? $event->prompt->model;

        $generation = $trace->generation($this->generationBodyFor($event, $model, $startTime));

        $generation->end(
            endTime: $this->formatTime($endTime),
            output: $response->text,
            usage: $this->mapUsage($response->usage),
        );
    }

    public function handleInvokingTool(InvokingTool $event): void
    {
        $this->toolStartTimes[$event->toolInvocationId] = microtime(true);

        $trace = $this->resolveTrace($event->invocationId, fn (): TraceBody => new TraceBody(
            name: 'laravel-ai-'.$this->getShortClassName($event->agent),
            metadata: ['source' => 'laravel-ai-auto-instrumentation'],
        ));
        $toolName = $this->getShortClassName($event->tool);

        $span = $trace->span(new SpanBody(
            name: "tool-{$toolName}",
            startTime: $this->formatTime($this->toolStartTimes[$event->toolInvocationId]),
            input: $event->arguments,
            type: ObservationType::Tool,
        ));

        $this->toolSpans[$event->toolInvocationId] = $span;
    }

    public function handleToolInvoked(ToolInvoked $event): void
    {
        $span = $this->toolSpans[$event->toolInvocationId] ?? null;

        if ($span === null) {
            return;
        }

        $span->end(
            endTime: $this->formatTime(microtime(true)),
            output: $event->result,
        );

        unset($this->toolSpans[$event->toolInvocationId], $this->toolStartTimes[$event->toolInvocationId]);
    }

    /**
     * A tool that throws sends `ToolFailed` instead of `ToolInvoked`, as does a
     * sub-agent that throws since laravel/ai 1.4.1. The span is ended as an error so
     * it is still exported and not kept open.
     */
    public function handleToolFailed(ToolFailed $event): void
    {
        $span = $this->toolSpans[$event->toolInvocationId] ?? null;

        if ($span === null) {
            return;
        }

        $span->end(
            endTime: $this->formatTime(microtime(true)),
            statusMessage: $event->exception->getMessage(),
            level: ObservationLevel::ERROR,
        );

        unset($this->toolSpans[$event->toolInvocationId], $this->toolStartTimes[$event->toolInvocationId]);
    }

    /**
     * @return array<string, string>
     */
    public function subscribe(): array
    {
        return [
            PromptingAgent::class => 'handlePromptingAgent',
            StreamingAgent::class => 'handlePromptingAgent',
            AgentPrompted::class => 'handleAgentPrompted',
            AgentStreamed::class => 'handleAgentPrompted',
            AgentFailed::class => 'handleAgentFailed',
            InvokingTool::class => 'handleInvokingTool',
            ToolInvoked::class => 'handleToolInvoked',
            ToolFailed::class => 'handleToolFailed',
        ];
    }

    private function traceBodyFor(PromptingAgent|AgentPrompted|AgentFailed $event): TraceBody
    {
        $context = $this->contextFor($event->prompt->agent);

        return new TraceBody(
            name: 'laravel-ai-'.$this->getShortClassName($event->prompt->agent),
            userId: $context->userId,
            sessionId: $context->sessionId,
            input: $event->prompt->prompt,
            metadata: [
                'model' => $event->prompt->model,
                'source' => 'laravel-ai-auto-instrumentation',
            ],
        );
    }

    /**
     * Completes the trace once the run is done. The response text becomes the
     * trace output only for traces this subscriber created, so a request trace or
     * a manual workflow trace keeps its own output. Session and user ids are sent
     * for every trace, since a new conversation only gets its id after the run.
     *
     * A trace this subscriber owns is also ended here: in v4 the root
     * observation is exported by `end()`. Adopted traces are left open for
     * whoever owns them.
     */
    private function completeTrace(LangfuseTrace $trace, AgentPrompted $event): void
    {
        $owned = isset($this->ownedInvocations[$event->invocationId]);

        $this->updateTrace($trace, $event, $owned);

        if (! $owned) {
            return;
        }

        $trace->end();

        $this->langfuse->setCurrentTrace(new NullLangfuseTrace);

        unset($this->traces[$event->invocationId], $this->ownedInvocations[$event->invocationId]);
    }

    private function updateTrace(LangfuseTrace $trace, AgentPrompted $event, bool $owned): void
    {
        $context = $this->contextFor($event->prompt->agent, $event->response);

        if (! $owned && $context->isEmpty()) {
            return;
        }

        $trace->update(new TraceBody(
            userId: $context->userId,
            sessionId: $context->sessionId,
            output: $owned ? $event->response->text : null,
        ));
    }

    private function contextFor(object $agent, ?object $response = null): ConversationContext
    {
        $context = $response === null
            ? ConversationContext::fromAgent($agent)
            : ConversationContext::fromResponse($response, $agent);

        return $context->only(
            session: $this->config->sessionTracingEnabled,
            user: $this->config->userTracingEnabled,
        );
    }

    /**
     * @param  Closure(): TraceBody  $body  Built only when a trace actually has to be created.
     */
    private function resolveTrace(string $invocationId, Closure $body): LangfuseTrace
    {
        if (isset($this->traces[$invocationId])) {
            return $this->traces[$invocationId];
        }

        $existing = $this->langfuse->currentTrace();

        if (! $existing instanceof NullLangfuseTrace) {
            $this->traces[$invocationId] = $existing;

            return $existing;
        }

        $trace = $this->langfuse->trace($body());
        $this->langfuse->setCurrentTrace($trace);
        $this->traces[$invocationId] = $trace;
        $this->ownedInvocations[$invocationId] = true;

        return $trace;
    }

    private function getShortClassName(object $object): string
    {
        $className = get_class($object);
        $parts = explode('\\', $className);

        return end($parts);
    }

    /**
     * Langfuse counts every token in exactly one usage key and prices each key on its
     * own, while laravel/ai's input count includes the tokens read from and written to
     * a prompt cache. The cached tokens therefore move out of `input` into their own
     * keys, named after the ones Langfuse maps OpenAI's cache details to. Reasoning
     * tokens stay inside `output`: providers bill them at the output rate, and a
     * separate key would be left unpriced by most model definitions.
     */
    private function mapUsage(TextUsage $usage): Usage
    {
        $details = array_filter([
            'input_cached_tokens' => $usage->cacheReadInputTokens,
            'input_cache_creation_tokens' => $usage->cacheWriteInputTokens,
        ], fn (?int $tokens): bool => $tokens !== null && $tokens > 0);

        return new Usage(
            input: $usage->uncachedInputTokens(),
            output: $usage->outputTokens,
            total: $usage->inputTokens + $usage->outputTokens,
            details: $details === [] ? null : $details,
        );
    }

    private function formatTime(float $microtime): string
    {
        $dt = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6f', $microtime));

        if ($dt === false) {
            return now()->toIso8601ZuluString();
        }

        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
