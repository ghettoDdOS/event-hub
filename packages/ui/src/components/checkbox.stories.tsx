import { Checkbox } from "@eventhub/ui/checkbox";
import { Field, FieldLabel } from "@eventhub/ui/field";
import type { Meta, StoryObj } from "@storybook/react-vite";
import { expect, userEvent, within } from "storybook/test";

const meta = {
  title: "UI/Checkbox",
  component: Checkbox,
  args: { disabled: false },
  render: (args) => (
    <Field orientation="horizontal">
      <Checkbox {...args} id="available" />
      <FieldLabel htmlFor="available">Places available</FieldLabel>
    </Field>
  ),
} satisfies Meta<typeof Checkbox>;
export default meta;
type Story = StoryObj<typeof meta>;

export const Keyboard: Story = {
  play: async ({ canvasElement }) => {
    const checkbox = within(canvasElement).getByRole("checkbox", { name: "Places available" });
    checkbox.focus();
    await userEvent.keyboard(" ");
    await expect(checkbox).toBeChecked();
    await userEvent.keyboard(" ");
    await expect(checkbox).not.toBeChecked();
  },
};

export const Disabled: Story = { args: { disabled: true, defaultChecked: true } };
