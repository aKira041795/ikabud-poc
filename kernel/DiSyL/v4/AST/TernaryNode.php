<?php

namespace Ikabud\Kernel\DiSyL\v4\AST;

/**
 * Inline conditional expression: condition ? trueExpr : falseExpr.
 * Distinct from the top-level tag desugaring so ternaries work inside
 * arrays, include parameters and component props.
 */
final class TernaryNode extends AbstractNode
{
    private AbstractNode $condition;
    private AbstractNode $whenTrue;
    private AbstractNode $whenFalse;

    public function __construct(
        array $span,
        AbstractNode $condition,
        AbstractNode $whenTrue,
        AbstractNode $whenFalse
    ) {
        parent::__construct($span);
        $this->condition = $condition;
        $this->whenTrue = $whenTrue;
        $this->whenFalse = $whenFalse;
    }

    public function getType(): string
    {
        return 'ternary';
    }

    public function getCondition(): AbstractNode
    {
        return $this->condition;
    }

    public function getWhenTrue(): AbstractNode
    {
        return $this->whenTrue;
    }

    public function getWhenFalse(): AbstractNode
    {
        return $this->whenFalse;
    }
}
