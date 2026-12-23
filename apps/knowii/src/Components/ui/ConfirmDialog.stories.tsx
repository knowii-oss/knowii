import { useId, useState } from 'react';
import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, fn, userEvent, waitFor, within } from 'storybook/test';
import { Button } from './Button';
import type { ConfirmDialogProps } from './ConfirmDialog';
import { ConfirmDialog } from './ConfirmDialog';
import { InputLabel } from './InputLabel';
import { TextInput } from './TextInput';

const TRIGGER_NAME = 'Delete the space';

/**
 * The button that opens the question, and the question. It closes when the action succeeds.
 */
function ConfirmDialogWithTrigger({ open: openAtStart, onClose, onConfirm, ...args }: ConfirmDialogProps) {
  const [open, setOpen] = useState(openAtStart);
  return (
    <>
      <Button variant="danger" onClick={() => setOpen(true)}>
        {TRIGGER_NAME}
      </Button>
      <ConfirmDialog
        {...args}
        open={open}
        onClose={() => {
          setOpen(false);
          onClose();
        }}
        onConfirm={
          onConfirm &&
          (async () => {
            const error = await onConfirm();
            if (error === undefined) {
              setOpen(false);
            }
            return error;
          })
        }
      />
    </>
  );
}

/**
 * The person types the name of the object: the confirm button is off until it is right
 */
function ConfirmDialogWithField(args: ConfirmDialogProps) {
  const id = useId();
  const [name, setName] = useState('');
  return (
    <ConfirmDialogWithTrigger {...args} hasRequiredField confirmDisabled={name !== 'Atlas Garden'}>
      <InputLabel htmlFor={id}>Type the name of the community to confirm: Atlas Garden</InputLabel>
      <TextInput
        id={id}
        wrapperClassName="mt-1"
        value={name}
        onChange={(event) => setName(event.target.value)}
        autoComplete="off"
        autoFocus
      />
    </ConfirmDialogWithTrigger>
  );
}

/**
 * The question before an action that is hard or impossible to undo: a delete, a leave, a change that opens a community to
 * everyone. The title names the object, the description says what goes and what stays, and the confirm button names the
 * action. For a form of several fields with an error per field, use a `Dialog`.
 *
 * Accessibility: the title names the dialog and the description describes it. "Cancel" has the first focus, or the field
 * that the person must fill. While the action runs, the confirm button is busy and keeps the focus. An error shows in the
 * dialog as an alert. After the close, the focus goes back to the button that opened it.
 */
const meta = {
  component: ConfirmDialog,
  render: (args) => <ConfirmDialogWithTrigger {...args} />,
  args: {
    open: true,
    onClose: fn(),
    onConfirm: fn(),
    title: 'Delete Garden talk?',
    description: 'The space and all its content are deleted.',
    cannotBeUndone: true,
    confirmLabel: 'Delete',
  },
  parameters: {
    // Each story of the docs page renders in its own frame: an open modal dialog covers the whole frame
    docs: { story: { inline: false, iframeHeight: '420px' } },
  },
} satisfies Meta<typeof ConfirmDialog>;

export default meta;
type Story = StoryObj<typeof meta>;

/**
 * The keyboard path: the question opens with the focus on "Cancel", so Enter does no harm, and the focus goes back to the
 * button
 */
export const KeyboardPath: Story = {
  args: { open: false },
  play: async ({ args, canvasElement, step }) => {
    const trigger = within(canvasElement).getByRole('button', { name: TRIGGER_NAME });
    const page = within(canvasElement.ownerDocument.body);

    await step('Enter on the button opens the question, with the focus on "Cancel"', async () => {
      await userEvent.tab();
      await userEvent.keyboard('{Enter}');
      const dialog = await page.findByRole('dialog', { name: 'Delete Garden talk?' });
      await expect(dialog).toHaveAccessibleDescription('The space and all its content are deleted. This cannot be undone.');
      await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Cancel' })).toHaveFocus());
    });

    await step('Enter on "Cancel" closes it, and nothing is deleted', async () => {
      await userEvent.keyboard('{Enter}');
      await waitFor(() => expect(page.queryByRole('dialog')).not.toBeInTheDocument());
      await expect(args.onConfirm).not.toHaveBeenCalled();
      await waitFor(() => expect(trigger).toHaveFocus());
    });
  },
};

export const Open: Story = {};

/**
 * A change that takes nothing away: the confirm button is not red
 */
export const NotDangerous: Story = {
  args: {
    title: 'Open this community to anyone with an account?',
    description: 'Anyone with an account can then join without an invitation.',
    cannotBeUndone: false,
    confirmLabel: 'Open the community',
    confirmVariant: 'primary',
  },
};

/**
 * The person types a name first: the field has the first focus
 */
export const WithRequiredField: Story = {
  args: {
    title: 'Delete Atlas Garden?',
    description: 'All its spaces and their content are deleted. Its members lose access.',
    confirmLabel: 'Delete the community',
  },
  render: (args) => <ConfirmDialogWithField {...args} />,
  play: async ({ args, canvasElement }) => {
    const dialog = await within(canvasElement.ownerDocument.body).findByRole('dialog', { name: 'Delete Atlas Garden?' });
    const field = within(dialog).getByRole('textbox');
    await waitFor(() => expect(field).toHaveFocus());
    await expect(within(dialog).getByRole('button', { name: 'Delete the community' })).toBeDisabled();
    await userEvent.type(field, 'Atlas Garden{Enter}');
    await waitFor(() => expect(args.onConfirm).toHaveBeenCalledOnce());
  },
};

/**
 * The action runs: the dialog does not close, and a second click does nothing
 */
export const Busy: Story = {
  args: { busy: true },
};

/**
 * The server refused: the dialog stays open with the reason
 */
export const WithError: Story = {
  args: { onConfirm: fn(async () => 'You can no longer delete this space.') },
  play: async ({ canvasElement }) => {
    const dialog = await within(canvasElement.ownerDocument.body).findByRole('dialog', { name: 'Delete Garden talk?' });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
    await expect(await within(dialog).findByRole('alert')).toHaveTextContent('You can no longer delete this space.');
  },
};

/**
 * The action is not possible now: the dialog says why, and only closes
 */
export const NotPossible: Story = {
  args: { title: 'Delete Start here?', description: 'Move or delete its 3 spaces first.', cannotBeUndone: false },
  // The args of the file give onConfirm: this story takes it away
  render: (args) => <ConfirmDialogWithTrigger {...args} onConfirm={undefined} />,
};

export const LongName: Story = {
  args: {
    title: `Remove ${'Name'.repeat(20)}?`,
    description: `${'Name'.repeat(20)} loses access to the community.`,
    cannotBeUndone: false,
    confirmLabel: `Remove ${'Name'.repeat(20)}`,
  },
};
