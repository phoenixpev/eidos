import MatrixField, {
    computeMatrixSummary,
    formatMatrixSummary,
    type MatrixColumnSchema,
    type MatrixColumnType,
    type MatrixRowDef,
    type MatrixSummaryType,
} from './fields/MatrixField.vue';

export const matrixPluginComponents = {
    matrix: MatrixField,
} as const;

export { MatrixField, computeMatrixSummary, formatMatrixSummary };
export type {
    MatrixColumnSchema,
    MatrixColumnType,
    MatrixRowDef,
    MatrixSummaryType,
};
