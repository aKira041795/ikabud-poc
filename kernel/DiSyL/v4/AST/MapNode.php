<?php

namespace Ikabud\Kernel\DiSyL\v4\AST;

/**
 * Associative array literal: ['label' => 'Total', 'value' => '...', ...].
 */
final class MapNode extends AbstractNode
{
    /** @var list<array{key: AbstractNode, value: AbstractNode}> */
    private array $entries;

    /**
     * @param list<array{key: AbstractNode, value: AbstractNode}> $entries
     */
    public function __construct(array $span, array $entries = [])
    {
        parent::__construct($span);
        $this->entries = $entries;
    }

    public function getType(): string
    {
        return 'map';
    }

    /** @return list<array{key: AbstractNode, value: AbstractNode}> */
    public function getEntries(): array
    {
        return $this->entries;
    }
}
