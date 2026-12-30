<?php

namespace Ikabud\Kernel\DiSyL\v4\AST;

final class KeyofNode extends AbstractNode
{
    private string $target;

    public function __construct(array $span, string $target)
    {
        parent::__construct($span);
        $this->target = trim($target);
    }

    public function getType(): string
    {
        return 'keyof';
    }

    public function getTarget(): string
    {
        return $this->target;
    }
}
