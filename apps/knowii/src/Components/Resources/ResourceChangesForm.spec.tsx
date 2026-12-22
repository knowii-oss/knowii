import { describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { CommunityResource } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { ResourceChangesForm } from './ResourceChangesForm';

const resource = {
  cuid: 'r1',
  type: 'article',
  type_chosen: false,
  level: 'beginner',
  capture_status: 'captured',
  capture: { markdown: null, word_count: 10, reading_time: 1, source: 'server', captured_at: new Date().toISOString() },
} as unknown as CommunityResource;

describe('ResourceChangesForm', () => {
  it('saves only the changed field, and warns that another type removes the copy of the page (#1246)', async () => {
    const update = vi.spyOn(knowiiApiClient.resources, 'update').mockResolvedValue({ ok: true, message: '', data: resource });
    const onSaved = vi.fn();
    render(
      <AppDataProvider>
        <ResourceChangesForm communityCuid="c1" spaceCuid="s1" resource={resource} onSaved={onSaved} />
      </AppDataProvider>,
    );
    expect(screen.getByText('Detected from the page.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();

    await userEvent.click(screen.getByLabelText('Type'));
    await userEvent.click(await screen.findByRole('option', { name: 'Video' }));

    expect(screen.getByText(/Only articles keep the copy of the page/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'r1', { type: 'video' }));
    expect(onSaved).toHaveBeenCalled();
  });

  it('does not say "detected" for a link kept without capture (#1294)', () => {
    render(
      <AppDataProvider>
        <ResourceChangesForm
          communityCuid="c1"
          spaceCuid="s1"
          resource={{ ...resource, capture_status: 'skipped', capture: null }}
          onSaved={vi.fn()}
        />
      </AppDataProvider>,
    );
    expect(screen.queryByText('Detected from the page.')).toBeNull();
  });
});
