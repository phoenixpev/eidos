import { expect, test, type APIRequestContext } from '@playwright/test';

const GUEST_FORM_ID = 'guest-intake-form';

async function readXsrfHeader(request: APIRequestContext): Promise<Record<string, string>> {
    const state = await request.storageState();
    const xsrf = state.cookies.find((cookie) => cookie.name === 'XSRF-TOKEN');
    if (!xsrf) {
        return {};
    }
    return {
        'X-XSRF-TOKEN': decodeURIComponent(xsrf.value),
    };
}

function tamperSignature(signedUrl: string): string {
    const parsed = new URL(signedUrl);
    const sig = parsed.searchParams.get('signature');
    expect(sig).toBeTruthy();
    const flippedFirst = sig![0] === 'a' ? 'b' : 'a';
    parsed.searchParams.set('signature', `${flippedFirst}${sig!.slice(1)}`);
    return parsed.toString();
}

function extractGuestUrlToken(signedUrl: string): string {
    const parsed = new URL(signedUrl);
    const prefix = `/_form-builder/guest/${GUEST_FORM_ID}/`;
    expect(parsed.pathname.startsWith(prefix)).toBe(true);
    return decodeURIComponent(parsed.pathname.slice(prefix.length));
}

test.describe('Compliance, availability, single-use guest links, and MCP boundary', () => {
    test('opens signed guestUrl with strict headers, mints form contextToken, submits once, and returns 410 on replay', async ({
        browser,
        page,
        baseURL,
    }) => {
        await page.goto('/demo/workflows');
        const guestUrlEl = page
            .locator('section[aria-labelledby="guest-intake-heading"] code')
            .first();
        await expect(guestUrlEl).toBeVisible();
        const guestUrl = ((await guestUrlEl.textContent()) ?? '').trim();
        expect(guestUrl).toContain(`/_form-builder/guest/${GUEST_FORM_ID}/`);

        // Open the single-use guest URL in a fresh isolated browser context.
        const guestContext = await browser.newContext({ baseURL });
        try {
            const guestShowRes = await guestContext.request.get(guestUrl, {
                headers: {
                    Accept: 'application/json',
                },
            });
            expect(guestShowRes.status()).toBe(200);
            expect(guestShowRes.headers()['referrer-policy']).toBe('no-referrer');
            expect(guestShowRes.headers()['cache-control']).toContain('no-store');

            const guestProps = (await guestShowRes.json()) as {
                id?: string;
                contextToken?: string;
                availability?: {
                    open?: boolean;
                    status?: string;
                    remaining?: number | null;
                };
            };
            expect(guestProps.id).toBe(GUEST_FORM_ID);
            expect(typeof guestProps.contextToken).toBe('string');
            expect(guestProps.contextToken!.length).toBeGreaterThanOrEqual(16);
            expect(guestProps.availability?.open).toBe(true);
            expect(guestProps.availability?.status).toBe('open');
            expect(guestProps.availability?.remaining).toBe(50);

            const xsrfHeaders = await readXsrfHeader(guestContext.request);

            // Prove minted contextToken carries purpose='form' by exercising the partial capture endpoint.
            const partialRes = await guestContext.request.post(
                `/_form-builder/${GUEST_FORM_ID}/partial`,
                {
                    headers: {
                        Accept: 'application/json',
                        'X-Form-Context-Token': guestProps.contextToken!,
                        ...xsrfHeaders,
                    },
                    data: {
                        values: {
                            applicant_name: 'Jordan Guest',
                            applicant_email: 'jordan@example.test',
                        },
                    },
                },
            );
            expect(partialRes.status()).toBe(204);

            // Submit the single-use GuestIntakeForm cleanly using the minted guest contextToken.
            const submitRes = await guestContext.request.post('/demo/workflows/guest', {
                headers: {
                    Accept: 'application/json',
                    'X-Form-Context-Token': guestProps.contextToken!,
                    ...xsrfHeaders,
                },
                data: {
                    applicant_name: 'Jordan Guest',
                    applicant_email: 'jordan@example.test',
                    inquiry_type: 'partnership',
                    request_details: 'Single-use guest intake E2E verification.',
                },
            });
            expect(submitRes.status()).toBe(200);
            const submitPayload = (await submitRes.json()) as {
                message?: string;
            };
            expect(submitPayload.message).toBe('Guest intake request received cleanly.');

            // Reopening the consumed single-use guest URL must return 410 Gone with strict headers.
            const replayRes = await guestContext.request.get(guestUrl, {
                headers: {
                    Accept: 'application/json',
                },
            });
            expect(replayRes.status()).toBe(410);
            expect(replayRes.headers()['referrer-policy']).toBe('no-referrer');
            expect(replayRes.headers()['cache-control']).toContain('no-store');
            const replayBody = (await replayRes.json()) as { error?: string };
            expect(replayBody.error).toBe('guest_link_consumed');
        } finally {
            await guestContext.close();
        }
    });

    test('rejects tampered signed guest URL with 403', async ({ page }) => {
        await page.goto('/demo/workflows');
        const guestUrl = ((await page
            .locator('section[aria-labelledby="guest-intake-heading"] code')
            .first()
            .textContent()) ?? '').trim();
        const tampered = tamperSignature(guestUrl);

        const res = await page.request.get(tampered, {
            headers: {
                Accept: 'application/json',
            },
        });
        // Laravel's `signed` middleware rejects invalid signatures with HTTP 403 before GuestFormController runs.
        expect(res.status()).toBe(403);
    });

    test('returns 404 from POST /_form-builder/mcp when FORM_BUILDER_MCP_ENABLED is false', async ({
        request,
    }) => {
        const res = await request.post('/_form-builder/mcp', {
            headers: {
                Accept: 'application/json',
            },
            data: {
                jsonrpc: '2.0',
                id: 1,
                method: 'initialize',
                params: {
                    protocolVersion: '2025-03-26',
                    capabilities: {},
                    clientInfo: { name: 'e2e-probe', version: '1.0.0' },
                },
            },
        });
        expect(res.status()).toBe(404);
    });

    test('rejects partial capture with missing, invalid, or wrong-purpose context token', async ({
        browser,
        page,
        baseURL,
    }) => {
        await page.goto('/demo/workflows');
        const guestUrl = ((await page
            .locator('section[aria-labelledby="guest-intake-heading"] code')
            .first()
            .textContent()) ?? '').trim();
        const rawGuestToken = extractGuestUrlToken(guestUrl);

        const ctx = await browser.newContext({ baseURL });
        try {
            // Establish a session cookie + XSRF token via a normal GET so VerifyFormContextToken runs (not 419 CSRF).
            const homeRes = await ctx.request.get('/');
            expect(homeRes.status()).toBe(200);
            const xsrfHeaders = await readXsrfHeader(ctx.request);

            // 1. Missing X-Form-Context-Token
            const missingRes = await ctx.request.post(`/_form-builder/${GUEST_FORM_ID}/partial`, {
                headers: {
                    Accept: 'application/json',
                    ...xsrfHeaders,
                },
                data: {
                    values: {
                        applicant_name: 'Missing Token',
                    },
                },
            });
            expect(missingRes.status()).toBe(403);
            expect(((await missingRes.json()) as { error?: string }).error).toBe(
                'invalid_context_token',
            );

            // 2. Forged/corrupted context token
            const badRes = await ctx.request.post(`/_form-builder/${GUEST_FORM_ID}/partial`, {
                headers: {
                    Accept: 'application/json',
                    'X-Form-Context-Token': 'forged-invalid-context-token',
                    ...xsrfHeaders,
                },
                data: {
                    values: {
                        applicant_name: 'Bad Token',
                    },
                },
            });
            expect(badRes.status()).toBe(403);
            expect(((await badRes.json()) as { error?: string }).error).toBe(
                'invalid_context_token',
            );

            // 3. Guest URL token (purpose='guest') must be rejected on regular form endpoints
            const wrongPurposeRes = await ctx.request.post(
                `/_form-builder/${GUEST_FORM_ID}/partial`,
                {
                    headers: {
                        Accept: 'application/json',
                        'X-Form-Context-Token': rawGuestToken,
                        ...xsrfHeaders,
                    },
                    data: {
                        values: {
                            applicant_name: 'Wrong Purpose',
                        },
                    },
                },
            );
            expect(wrongPurposeRes.status()).toBe(403);
            expect(((await wrongPurposeRes.json()) as { error?: string }).error).toBe(
                'invalid_context_token',
            );
        } finally {
            await ctx.close();
        }
    });
});
