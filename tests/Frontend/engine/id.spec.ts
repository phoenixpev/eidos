import { describe, expect, it } from 'vitest';
import {
    buildFieldCountId,
    buildFieldErrorId,
    buildFieldHintId,
    buildFieldId,
    buildStepId,
    slugify,
} from '@/engine/id';

describe('SSR-safe deterministic ID helpers (IdHelper parity)', () => {
    it.each([
        ['OnboardingForm', 'onboardingform'],
        ['onboarding-form', 'onboarding-form'],
        ['billing.address.line_1', 'billing-address-line_1'],
        ['items.0.qty', 'items-0-qty'],
        ['  Hello   World!!  ', 'hello-world'],
        ['foo..bar///baz', 'foo-bar-baz'],
        ['A_B-C.D', 'a_b-c-d'],
        ['---trimmed---', 'trimmed'],
        ['', ''],
    ])('slugify(%j) === %j (matches PHP IdHelper::slug)', (input, expected) => {
        expect(slugify(input)).toBe(expected);
    });

    it('generates identical deterministic IDs across repeated invocations (no random counters)', () => {
        const first = buildFieldId('onboarding-form', 'billing.postal_code');
        const second = buildFieldId('onboarding-form', 'billing.postal_code');
        expect(first).toBe('fb-onboarding-form-billing-postal_code');
        expect(second).toBe(first);
    });

    it('matches PHP IdHelper::make format for nested and repeater paths', () => {
        expect(buildFieldId('OrderForm', 'items.0.unit_price')).toBe(
            'fb-orderform-items-0-unit_price',
        );
        expect(buildFieldId('user_profile', 'contact.email')).toBe('fb-user_profile-contact-email');
    });

    it('falls back to "form" / "field" / "step" when slugified input is empty', () => {
        expect(buildFieldId('!!!', '???')).toBe('fb-form-field');
        expect(buildStepId('!!!', '   ')).toBe('fb-form-step-step');
    });

    it('derives hint, error, count, and step IDs deterministically', () => {
        const fieldId = buildFieldId('contact', 'message');
        expect(buildFieldHintId(fieldId)).toBe('fb-contact-message-hint');
        expect(buildFieldErrorId(fieldId)).toBe('fb-contact-message-error');
        expect(buildFieldCountId(fieldId)).toBe('fb-contact-message-count');
        expect(buildStepId('Onboarding', 'Company Details')).toBe(
            'fb-onboarding-step-company-details',
        );
    });
});
