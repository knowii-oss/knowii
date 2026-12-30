import type { Meta, StoryObj } from '@storybook/react-vite';
import { useState } from 'react';
import { DialogPanel, DialogTitle, Transition } from '@headlessui/react';
import { Button } from './Button';
import { PanelRoot } from './PanelRoot';

const meta = {
  component: PanelRoot,
  args: { onClose: () => undefined },
} satisfies Meta<typeof PanelRoot>;

export default meta;

type Story = StoryObj<typeof meta>;

/**
 * The base of `Dialog`, `Drawer` and `ImageViewer`. A page uses one of these, not this one
 */
export const Playground: Story = {
  render: function Render() {
    const [open, setOpen] = useState(false);
    return (
      <>
        <Button onClick={() => setOpen(true)}>Open</Button>
        <Transition show={open}>
          <PanelRoot onClose={() => setOpen(false)} className="relative z-50">
            <DialogPanel className="fixed inset-x-4 top-4 rounded-xl border border-border bg-surface p-4 text-primary">
              <DialogTitle className="font-bold">A window</DialogTitle>
              <Button onClick={() => setOpen(false)}>Close</Button>
            </DialogPanel>
          </PanelRoot>
        </Transition>
      </>
    );
  },
};
