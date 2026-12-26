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
        /** It is sent a key when there is one and asked all the same when there is none: whether one is needed, whoever runs the service decides. */
        public bool $keyIsOptional = false,
        /** What an address looks like, for a kind that has none of its own. */
        public string $addressExample = '',
    ) {}

    /** Whether a key can be given to it at all. */
    public function takesKey(): bool
    {
        return $this->needsKey || $this->keyIsOptional;
    }
}
