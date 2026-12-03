<?php declare(strict_types=1);

namespace PhpParserBench;

use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

// Sparse, deterministic edits, similar to what refactoring tools do
final class MutatingVisitor extends NodeVisitorAbstract {
    public function leaveNode(Node $node) {
        if ($node instanceof Node\Stmt\ClassMethod) {
            $node->name = new Node\Identifier($node->name->toString() . 'Renamed');
            if ($node->stmts !== null && count($node->stmts) > 1) {
                array_shift($node->stmts);
            }
        } elseif ($node instanceof Node\Scalar\String_ && strlen($node->value) % 3 === 0) {
            return new Node\Scalar\String_($node->value . '!');
        } elseif ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier
            && strlen($node->name->name) % 4 === 0) {
            $node->args[] = new Node\Arg(new Node\Expr\Variable('extra'));
        } elseif ($node instanceof Node\Stmt\Return_ && $node->expr instanceof Node\Expr\Variable) {
            return new Node\Stmt\Return_(new Node\Expr\BinaryOp\Coalesce($node->expr, new Node\Expr\ConstFetch(new Node\Name('null'))));
        }
        return null;
    }
}
