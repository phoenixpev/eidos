<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Exceptions\InvalidSchemaDefinitionException;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Layouts\QuestionPool;
use Eidos\Forms\Randomization\RandomizerService;

final class QuestionPoolDrawer
{
    public function __construct(
        private readonly RandomizerService $randomizer = new RandomizerService,
    ) {}

    /**
     * Draw children from a QuestionPool deterministically for the given seed.
     *
     * @return list<NodeContract>
     *
     * @throws InvalidSchemaDefinitionException
     */
    public function draw(QuestionPool $pool, int $seed): array
    {
        $children = $pool->getChildren();
        $spec = $pool->getDraw();

        if ($spec === null) {
            return $pool->shouldKeepOrder()
                ? $children
                : $this->randomizer->shuffleWithPins($children, $pool->getPath(), 'children', $seed);
        }

        if (is_int($spec)) {
            if ($spec > count($children)) {
                throw new InvalidSchemaDefinitionException(
                    "QuestionPool [{$pool->getName()}] requests {$spec} questions but only ".count($children).' are available.',
                    ['code' => 'E_POOL_TOO_SMALL', 'pool' => $pool->getName(), 'requested' => $spec, 'available' => count($children)],
                );
            }

            $drawn = $this->randomizer->pick($children, $spec, $pool->getPath(), 'draw', $seed);

            return $pool->shouldKeepOrder()
                ? $this->preserveAuthoredOrder($children, $drawn)
                : $this->randomizer->shuffleWithPins($drawn, $pool->getPath(), 'children', $seed);
        }

        /** @var list<NodeContract> $selected */
        $selected = [];
        /** @var array<int, true> $usedIndices */
        $usedIndices = [];

        foreach ($spec as $tag => $count) {
            /** @var list<int> $matchingIndices */
            $matchingIndices = [];
            foreach ($children as $index => $child) {
                if (isset($usedIndices[$index])) {
                    continue;
                }
                if (in_array($tag, $this->nodeTags($child), true)) {
                    $matchingIndices[] = $index;
                }
            }

            if ($count > count($matchingIndices)) {
                throw new InvalidSchemaDefinitionException(
                    "QuestionPool [{$pool->getName()}] requests {$count} questions for tag [{$tag}] but only ".count($matchingIndices).' are available.',
                    ['code' => 'E_POOL_TOO_SMALL', 'pool' => $pool->getName(), 'tag' => $tag, 'requested' => $count, 'available' => count($matchingIndices)],
                );
            }

            $pickedIndices = $this->randomizer->pick(
                $matchingIndices,
                $count,
                "{$pool->getPath()}:{$tag}",
                'draw',
                $seed,
            );

            foreach ($pickedIndices as $pickedIndex) {
                $usedIndices[$pickedIndex] = true;
                $selected[] = $children[$pickedIndex];
            }
        }

        return $pool->shouldKeepOrder()
            ? $this->preserveAuthoredOrder($children, $selected)
            : $this->randomizer->shuffleWithPins($selected, $pool->getPath(), 'children', $seed);
    }

    /**
     * Return drawn child paths (useful for persisting `form_quiz_attempts.drawn_questions`).
     *
     * @param  list<NodeContract>  $drawn
     * @return list<string>
     */
    public function extractPaths(array $drawn): array
    {
        $paths = [];
        foreach ($drawn as $node) {
            if ($node instanceof AbstractField) {
                $paths[] = $node->getPath();
            } else {
                $paths[] = $node->getName();
            }
        }

        return $paths;
    }

    /**
     * @return list<string>
     */
    private function nodeTags(NodeContract $node): array
    {
        if ($node instanceof AbstractOptionField || $node instanceof MatrixField) {
            return $node->getQuizTags();
        }

        if (method_exists($node, 'getQuizTags')) {
            /** @var mixed $tags */
            $tags = $node->getQuizTags();
            if (is_array($tags)) {
                $list = [];
                foreach ($tags as $tag) {
                    if (is_string($tag)) {
                        $list[] = $tag;
                    }
                }

                return $list;
            }
        }

        return [];
    }

    /**
     * @param  list<NodeContract>  $authored
     * @param  list<NodeContract>  $drawn
     * @return list<NodeContract>
     */
    private function preserveAuthoredOrder(array $authored, array $drawn): array
    {
        /** @var array<int, true> $drawnObjectIds */
        $drawnObjectIds = [];
        foreach ($drawn as $node) {
            $drawnObjectIds[spl_object_id($node)] = true;
        }

        $ordered = [];
        foreach ($authored as $node) {
            if (isset($drawnObjectIds[spl_object_id($node)])) {
                $ordered[] = $node;
            }
        }

        return $ordered;
    }
}
