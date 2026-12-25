import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen } from '@testing-library/react';
import { HttpNetworkError, HttpResponseError } from '@inertiajs/core';
import { http, router } from '@inertiajs/react';
import { AppDataProvider } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { LOST_CONNECTION, LostConnection } from './LostConnection';

/*
 * A visit without an answer, with the real router of Inertia: only the network is replaced
 */
const URL_OF_THE_VISIT = '/community/harbour';
const page = { component: 'Home', url: '/', version: 'spec', props: { errors: {} }, flash: {}, rescuedProps: [], rememberedState: {} };

const answers = (status: number, data: string) => () =>
  Promise.reject(new HttpResponseError(`Request failed with status ${status}`, { status, data, headers: {} }, URL_OF_THE_VISIT));
const noNetwork = () => Promise.reject(new HttpNetworkError('Network error', URL_OF_THE_VISIT));

const visit = async (request: () => Promise<never>, options: Parameters<typeof router.visit>[1] = {}) => {
  http.setClient({ request });
  await act(async () => {
    await new Promise<void>((resolve) => {
      router.visit(URL_OF_THE_VISIT, { ...options, onFinish: () => resolve() });
    });
    await new Promise((resolve) => setTimeout(resolve, 0));
  });
};
const panel = () => document.querySelector('dialog');
const message = () => screen.queryByText(LOST_CONNECTION.summary);

describe('LostConnection', () => {
  beforeEach(() => {
    HTMLDialogElement.prototype.showModal = vi.fn();
    router.init({
      initialPage: page as never,
      resolveComponent: () => Promise.resolve(() => null) as never,
      swapComponent: () => Promise.resolve(),
    });
    render(
      <AppDataProvider>
        <Toaster />
        <LostConnection />
      </AppDataProvider>,
    );
  });
  afterEach(() => {
    document.querySelectorAll('dialog').forEach((dialog) => dialog.remove());
  });

  it.each([
    ['a click without a network', noNetwork, {}],
    ['a form without a network', noNetwork, { method: 'post' as const }],
    ['an answer of a proxy with nothing in it', answers(502, ''), {}],
    ['an answer of white space', answers(504, ' \n'), {}],
  ])('says that the server cannot be reached, without an empty panel: %s', async (_name, request, options) => {
    await visit(request, options);

    expect(message()).toBeInTheDocument();
    expect(screen.getByText(LOST_CONNECTION.detail)).toBeInTheDocument();
    expect(panel()).toBeNull();
  });

  it('says it again at the next try', async () => {
    await visit(noNetwork);
    await visit(noNetwork);

    expect(screen.getAllByText(LOST_CONNECTION.summary)).toHaveLength(2);
  });

  it.each([
    ['without a network', noNetwork],
    ['with an empty answer', answers(502, '')],
  ])('says nothing for a load in the background %s', async (_name, request) => {
    // Without a message, the error goes on: Vitest would count it
    const stop = router.on('networkError', (event) => event.preventDefault());
    await visit(request, { async: true });
    stop();

    expect(message()).toBeNull();
    expect(panel()).toBeNull();
  });

  it('leaves an answer with a text to Inertia', async () => {
    await visit(answers(500, '<p>An error</p>'));

    expect(message()).toBeNull();
    expect(panel()).not.toBeNull();
  });
});
