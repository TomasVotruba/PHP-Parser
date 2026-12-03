<?php declare(strict_types=1);

namespace PhpParser\Internal;

use PhpParser\Lexer;
use PhpParser\Token;

class TokenStreamTest extends \PHPUnit\Framework\TestCase {
    private const CODE = "<?php\nfunction foo() {\n    if (\$a) {\n        bar();\n    }\n}\n";

    public function testGetTokenCodeMatchesTokenTexts(): void {
        $tokens = (new Lexer())->tokenize(self::CODE);
        $this->assertTokenCode($tokens);
    }

    public function testGetTokenCodeWithInconsistentPositions(): void {
        // Positions that are not offsets into the code must not be used for slicing
        $tokens = array_map(fn (Token $token) => new Token($token->id, $token->text, $token->line, 0),
            (new Lexer())->tokenize(self::CODE));
        $this->assertTokenCode($tokens);
    }

    public function testGetIndentationBefore(): void {
        $tokens = (new Lexer())->tokenize(self::CODE);
        $stream = new TokenStream($tokens, 4);

        $indents = [];
        foreach ($tokens as $i => $token) {
            if ($token->id === \T_STRING || $token->id === \T_IF) {
                $indents[$token->text] = $stream->getIndentationBefore($i);
            }
        }
        $this->assertSame(['foo' => 0, 'if' => 4, 'bar' => 8], $indents);
        $this->assertSame(0, $stream->getIndentationBefore(\count($tokens)));
    }

    /** @param Token[] $tokens */
    private function assertTokenCode(array $tokens): void {
        $stream = new TokenStream($tokens, 4);
        $count = \count($tokens);
        for ($from = 0; $from < $count; $from++) {
            for ($to = $from; $to < $count; $to++) {
                $expected = implode('', array_map(fn (Token $token) => $token->text, \array_slice($tokens, $from, $to - $from)));
                $this->assertSame($expected, $stream->getTokenCode($from, $to, 0));
            }
        }
        $this->assertSame('', $stream->getTokenCode(3, 2, 0));
    }
}
