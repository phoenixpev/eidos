import type { Component } from 'vue';
import CalculatedField from '../components/fields/CalculatedField.vue';
import CheckboxField from '../components/fields/CheckboxField.vue';
import CheckboxGroupField from '../components/fields/CheckboxGroupField.vue';
import ComboboxField from '../components/fields/ComboboxField.vue';
import CurrencyField from '../components/fields/CurrencyField.vue';
import DatePickerField from '../components/fields/DatePickerField.vue';
import DateRangePickerField from '../components/fields/DateRangePickerField.vue';
import DateTimePickerField from '../components/fields/DateTimePickerField.vue';
import DurationField from '../components/fields/DurationField.vue';
import AlertElement from '../components/fields/display/AlertElement.vue';
import DividerElement from '../components/fields/display/DividerElement.vue';
import HeadingElement from '../components/fields/display/HeadingElement.vue';
import ParagraphElement from '../components/fields/display/ParagraphElement.vue';
import SummaryElement from '../components/fields/display/SummaryElement.vue';
import FileUploadField from '../components/fields/FileUploadField.vue';
import HiddenField from '../components/fields/HiddenField.vue';
import ImageUploadField from '../components/fields/ImageUploadField.vue';
import MonthPickerField from '../components/fields/MonthPickerField.vue';
import MorphToSelectField from '../components/fields/MorphToSelectField.vue';
import MultiSelectField from '../components/fields/MultiSelectField.vue';
import NumberField from '../components/fields/NumberField.vue';
import PasswordField from '../components/fields/PasswordField.vue';
import RadioGroupField from '../components/fields/RadioGroupField.vue';
import SegmentedControlField from '../components/fields/SegmentedControlField.vue';
import SelectField from '../components/fields/SelectField.vue';
import TagInputField from '../components/fields/TagInputField.vue';
import TextareaField from '../components/fields/TextareaField.vue';
import TextField from '../components/fields/TextField.vue';
import TimePickerField from '../components/fields/TimePickerField.vue';
import ToggleField from '../components/fields/ToggleField.vue';
import TreeSelectField from '../components/fields/TreeSelectField.vue';
import UnitNumberField from '../components/fields/UnitNumberField.vue';
import WeekPickerField from '../components/fields/WeekPickerField.vue';
import YearPickerField from '../components/fields/YearPickerField.vue';
import BlockBuilderLayout from '../components/layouts/BlockBuilderLayout.vue';
import ColumnsLayout from '../components/layouts/ColumnsLayout.vue';
import FieldsetLayout from '../components/layouts/FieldsetLayout.vue';
import FlexLayout from '../components/layouts/FlexLayout.vue';
import GridLayout from '../components/layouts/GridLayout.vue';
import GroupLayout from '../components/layouts/GroupLayout.vue';
import QuestionPoolLayout from '../components/layouts/QuestionPoolLayout.vue';
import RepeaterLayout from '../components/layouts/RepeaterLayout.vue';
import SectionLayout from '../components/layouts/SectionLayout.vue';
import StepLayout from '../components/layouts/StepLayout.vue';
import TableRepeaterLayout from '../components/layouts/TableRepeaterLayout.vue';
import TabsLayout from '../components/layouts/TabsLayout.vue';

// Enumerable getters defer SFC binding reads past circular module initialization.
export const defaultFieldComponents: Record<string, Component> = {
    get text() { return TextField; },
    get password() { return PasswordField; },
    get textarea() { return TextareaField; },
    get number() { return NumberField; },
    get currency() { return CurrencyField; },
    get hidden() { return HiddenField; },
    get select() { return SelectField; },
    get 'multi-select'() { return MultiSelectField; },
    get combobox() { return ComboboxField; },
    get checkbox() { return CheckboxField; },
    get 'checkbox-group'() { return CheckboxGroupField; },
    get 'radio-group'() { return RadioGroupField; },
    get toggle() { return ToggleField; },
    get 'segmented-control'() { return SegmentedControlField; },
    get 'tag-input'() { return TagInputField; },
    get date() { return DatePickerField; },
    get time() { return TimePickerField; },
    get datetime() { return DateTimePickerField; },
    get 'date-range'() { return DateRangePickerField; },
    get file() { return FileUploadField; },
    get image() { return ImageUploadField; },
    get calculated() { return CalculatedField; },
    get 'tree-select'() { return TreeSelectField; },
    get duration() { return DurationField; },
    get month() { return MonthPickerField; },
    get year() { return YearPickerField; },
    get week() { return WeekPickerField; },
    get 'unit-number'() { return UnitNumberField; },
    get 'morph-to-select'() { return MorphToSelectField; },
};

export const defaultDisplayComponents: Record<string, Component> = {
    get alert() { return AlertElement; },
    get heading() { return HeadingElement; },
    get paragraph() { return ParagraphElement; },
    get divider() { return DividerElement; },
    get summary() { return SummaryElement; },
};

export const defaultLayoutComponents: Record<string, Component> = {
    get grid() { return GridLayout; },
    get columns() { return ColumnsLayout; },
    get flex() { return FlexLayout; },
    get section() { return SectionLayout; },
    get fieldset() { return FieldsetLayout; },
    get group() { return GroupLayout; },
    get tabs() { return TabsLayout; },
    get step() { return StepLayout; },
    get repeater() { return RepeaterLayout; },
    get table_repeater() { return TableRepeaterLayout; },
    get block_builder() { return BlockBuilderLayout; },
    get 'question-pool'() { return QuestionPoolLayout; },
};

// Built-in action types render natively in ActionButton.vue; registering ActionButton here would recurse.
export const defaultActionComponents: Record<string, Component> = {};
