import {
  Select,
  SelectContent,
  SelectGroup,
  SelectItem,
  SelectLabel,
  SelectTrigger,
  SelectValue,
} from "@eventhub/ui/select";
import type { Meta, StoryObj } from "@storybook/react-vite";
import { expect, userEvent, waitFor, within } from "storybook/test";

const items = [
  { value: "any", label: "Any city" },
  { value: "kazan", label: "Kazan" },
  { value: "moscow", label: "Moscow" },
];

const meta = {
  title: "UI/Select",
  render: () => (
    <Select items={items} defaultValue="any">
      <SelectLabel>City</SelectLabel>
      <SelectTrigger>
        <SelectValue />
      </SelectTrigger>
      <SelectContent>
        <SelectGroup>
          {items.map(({ value, label }) => (
            <SelectItem key={value} value={value}>
              {label}
            </SelectItem>
          ))}
        </SelectGroup>
      </SelectContent>
    </Select>
  ),
} satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Keyboard: Story = {
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    const page = within(canvasElement.ownerDocument.body);
    const trigger = canvas.getByRole("combobox", { name: "City" });
    trigger.focus();
    await userEvent.keyboard("{Enter}");
    await page.findByRole("listbox");
    await waitFor(() => expect(page.getByRole("option", { name: "Any city" })).toHaveFocus());
    await userEvent.keyboard("{ArrowDown}{Enter}");
    await waitFor(() => expect(trigger).toHaveTextContent("Kazan"));
    await waitFor(() => expect(trigger).toHaveFocus());
    await userEvent.keyboard(" ");
    await page.findByRole("listbox");
    await userEvent.keyboard("{Escape}");
    await waitFor(() => expect(page.queryByRole("listbox")).not.toBeInTheDocument());
    await waitFor(() => expect(trigger).toHaveFocus());
  },
};
