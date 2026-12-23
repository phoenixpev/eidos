import {
    collectFieldNodes as coreCollectFieldNodes,
    getBlockDefinitions as coreGetBlockDefinitions,
    isBlockBuilderNode as coreIsBlockBuilderNode,
    type ContainerSchemaLike,
    type SchemaNodeLike,
} from '@eidos/form-builder-core';
import type {
    BlockDefinitionSchema,
    ContainerSchema,
    FieldSchema,
    SchemaNode,
} from '../types';

export {
    cloneValue,
    collectFieldPaths,
    deepEqual,
    deleteByPathMutable,
    getBlockBuilderKeys,
    getByPath,
    getPathSegments,
    getWildcardByPath,
    isConditionAst,
    isDescendantPath,
    isPlainObject,
    isSafeKey,
    joinPath,
    nodeTreeContainsPath,
    remapRepeaterErrors,
    resolveFieldModelPath,
    resolveFieldPath,
    setByPathMutable,
} from '@eidos/form-builder-core';

export function isBlockBuilderNode(
    node: SchemaNodeLike | SchemaNode,
): node is ContainerSchema & { component: 'block_builder' } {
    return coreIsBlockBuilderNode(node as SchemaNodeLike);
}

export function getBlockDefinitions(node: ContainerSchema): BlockDefinitionSchema[] {
    return coreGetBlockDefinitions(node as ContainerSchemaLike) as BlockDefinitionSchema[];
}

export function collectFieldNodes(
    nodes: readonly (SchemaNode | SchemaNodeLike)[],
    options?: { includeRepeaters?: boolean },
): FieldSchema[] {
    return coreCollectFieldNodes(nodes as SchemaNodeLike[], options) as FieldSchema[];
}
