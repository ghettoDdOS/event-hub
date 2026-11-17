import { Button } from "@eventhub/ui/button";
import {
  Dialog,
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from "@eventhub/ui/dialog";
import { Field, FieldLabel } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";
import type { Meta, StoryObj } from "@storybook/react-vite";
import { expect, userEvent, within, waitFor } from "storybook/test";

const meta = {
  title: "UI/Dialog",
  component: Dialog,
  args: { modal: true },
  argTypes: { modal: { control: "boolean" } },
  render: (args) => (
    <Dialog {...args}>
      <DialogTrigger render={<Button />}>Edit profile</DialogTrigger>
      <DialogContent showCloseButton={false}>
        <DialogHeader>
          <DialogTitle>Edit profile</DialogTitle>
          <DialogDescription>Change your display name.</DialogDescription>
        </DialogHeader>
        <Field>
          <FieldLabel htmlFor="dialog-name">Display name</FieldLabel>
          <Input id="dialog-name" autoComplete="name" />
        </Field>
        <DialogClose render={<Button variant="outline" />}>Cancel</DialogClose>
      </DialogContent>
    </Dialog>
  ),
} satisfies Meta<typeof Dialog>;
export default meta;
type Story = StoryObj<typeof meta>;

export const Default: Story = {};
export const KeyboardAndFocus: Story = {
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    const body = within(canvasElement.ownerDocument.body);
    const trigger = canvas.getByRole("button", { name: "Edit profile" });
    trigger.focus();
    await userEvent.keyboard("{Enter}");
    const dialog = await body.findByRole("dialog", { name: "Edit profile" });
    const input = within(dialog).getByRole("textbox", { name: "Display name" });
    const cancel = within(dialog).getByRole("button", { name: "Cancel" });
    await waitFor(() => expect(input).toHaveFocus());
    await userEvent.tab({ shift: true });
    await waitFor(() => expect(cancel).toHaveFocus());
    await userEvent.tab();
    await waitFor(() => expect(input).toHaveFocus());
    await userEvent.tab();
    await waitFor(() => expect(cancel).toHaveFocus());
    await userEvent.keyboard("{Escape}");
    await waitFor(() => expect(body.queryByRole("dialog")).not.toBeInTheDocument());
    await waitFor(() => expect(trigger).toHaveFocus());
    await userEvent.keyboard(" ");
    const reopened = await body.findByRole("dialog", { name: "Edit profile" });
    await userEvent.click(within(reopened).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(body.queryByRole("dialog")).not.toBeInTheDocument());
    await waitFor(() => expect(trigger).toHaveFocus());
  },
};

export const OpenAccessibility: Story = {
  play: async ({ canvasElement }) => {
    await userEvent.click(within(canvasElement).getByRole("button", { name: "Edit profile" }));
    const dialog = await within(canvasElement.ownerDocument.body).findByRole("dialog", {
      name: "Edit profile",
    });
    await waitFor(() => expect(dialog).toBeVisible());
  },
};
