<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Model;

/** A kind of provider a connection can be made to, as somebody choosing one needs to know it. */
final readonly class LlmProviderType
{
    public function __construct(
        /** What {@see LlmConnection::$provider} names. */
        public string $name,
        public string $title,
        /** Its public address; '' when every install has one of its own, which a connection then has to name. */
        public string $address,
        /** One of its models, as an example. */
        public string $model,
        public bool $needsKey,
    ) {}
}
