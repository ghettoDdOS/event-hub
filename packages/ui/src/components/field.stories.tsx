import { Field, FieldDescription, FieldError, FieldGroup, FieldLabel } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";
import type { Meta, StoryObj } from "@storybook/react-vite";
import { expect, userEvent, within } from "storybook/test";

const meta = {
  title: "UI/Field",
  component: Field,
  args: { orientation: "vertical" },
  argTypes: {
    orientation: { control: "select", options: ["vertical", "horizontal", "responsive"] },
  },
  render: (args) => (
    <FieldGroup className="max-w-sm">
      <Field {...args}>
        <FieldLabel htmlFor="email">Email</FieldLabel>
        <FieldDescription id="email-hint">Used for notifications.</FieldDescription>
        <Input id="email" type="email" autoComplete="email" aria-describedby="email-hint" />
      </Field>
    </FieldGroup>
  ),
} satisfies Meta<typeof Field>;
export default meta;
type Story = StoryObj<typeof meta>;

export const Default: Story = {};
export const Invalid: Story = {
  render: () => (
    <FieldGroup className="max-w-sm">
      <Field data-invalid>
        <FieldLabel htmlFor="invalid-email">Email</FieldLabel>
        <FieldDescription id="invalid-hint">Used for notifications.</FieldDescription>
        <Input
          id="invalid-email"
          type="email"
          autoComplete="email"
          defaultValue="invalid"
          aria-invalid
          aria-describedby="invalid-hint email-error"
        />
        <FieldError id="email-error">Enter a valid email address.</FieldError>
      </Field>
    </FieldGroup>
  ),
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    const input = canvas.getByRole("textbox", { name: "Email" });
    await expect(input).toHaveAttribute("aria-invalid", "true");
    await expect(input).toHaveAccessibleDescription(
      "Used for notifications. Enter a valid email address.",
    );
    await expect(canvas.getByRole("alert")).toHaveTextContent("Enter a valid email address.");
    await userEvent.click(canvas.getByText("Email", { selector: "label" }));
    await expect(input).toHaveFocus();
    await userEvent.clear(input);
    await userEvent.type(input, "ada@example.test");
    await expect(input).toHaveValue("ada@example.test");
  },
};
