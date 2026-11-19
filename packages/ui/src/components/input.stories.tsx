import { Field, FieldLabel } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";
import type { Meta, StoryObj } from "@storybook/react-vite";
import { expect, userEvent, within } from "storybook/test";

const meta = {
  title: "UI/Input",
  component: Input,
  args: { id: "display-name", autoComplete: "name", disabled: false, placeholder: "Ada" },
  argTypes: { disabled: { control: "boolean" }, placeholder: { control: "text" } },
  render: (args) => (
    <Field className="max-w-sm">
      <FieldLabel htmlFor={args.id}>Display name</FieldLabel>
      <Input {...args} />
    </Field>
  ),
} satisfies Meta<typeof Input>;
export default meta;
type Story = StoryObj<typeof meta>;

export const Default: Story = {
  play: async ({ canvasElement }) => {
    const input = within(canvasElement).getByRole("textbox", { name: "Display name" });
    await userEvent.type(input, "Ada");
    await expect(input).toHaveValue("Ada");
  },
};
export const Disabled: Story = { args: { disabled: true, defaultValue: "Ada" } };
