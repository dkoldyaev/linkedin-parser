<?php

declare(strict_types=1);

namespace App\Service\Llm;

use InvalidArgumentException;

class LlmManager
{
    public function __construct(
        private readonly string $defaultProviderName,
        private readonly MockLlmProvider $mockProvider,
        private readonly MistralLlmProvider $mistralProvider,
    ) {
    }

    public function getProvider(string $providerName): LlmProviderInterface
    {
        return match (strtolower(trim($providerName))) {
            'mock' => $this->mockProvider,
            'mistral' => $this->mistralProvider,
            default => throw new InvalidArgumentException(sprintf('Unsupported LLM provider: "%s"', $providerName)),
        };
    }

    public function getDefaultProvider(): LlmProviderInterface
    {
        return $this->getProvider($this->defaultProviderName);
    }
}
