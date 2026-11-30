import { Button, ButtonLink } from "@eventhub/ui/button";
import type { Meta, StoryObj } from "@storybook/react-vite";
import { useState } from "react";
import { expect, userEvent, waitFor, within } from "storybook/test";

const meta = {
  title: "UI/Button",
  component: Button,
  args: { children: "Continue", variant: "default", size: "default", disabled: false },
  argTypes: {
    variant: {
      control: "select",
      options: ["default", "outline", "secondary", "ghost", "destructive", "link"],
    },
    size: { control: "select", options: ["default", "xs", "sm", "lg"] },
    disabled: { control: "boolean" },
  },
} satisfies Meta<typeof Button>;
export default meta;
type Story = StoryObj<typeof meta>;

export const Default: Story = {};
export const Outline: Story = { args: { variant: "outline" } };

export const NavigationLink: Story = {
  render: () => (
    <ButtonLink href="#calendar" variant="outline">
      Open calendar
    </ButtonLink>
  ),
  play: async ({ canvasElement }) => {
    const link = within(canvasElement).getByRole("link", { name: "Open calendar" });
    await expect(link).toHaveAttribute("href", "#calendar");
    await userEvent.tab();
    await expect(link).toHaveFocus();
  },
};

export const StateClassName: Story = {
  render: () => {
    const [disabled, setDisabled] = useState(false);
    return (
      <div className="flex gap-4">
        <Button onClick={() => setDisabled(!disabled)}>Toggle disabled</Button>
        <Button
          variant="secondary"
          size="sm"
          disabled={disabled}
          className={(state) =>
            state.disabled ? "consumer-disabled h-12" : "consumer-enabled h-10"
          }
        >
          Stateful class
        </Button>
      </div>
    );
  },
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    const button = canvas.getByRole("button", { name: "Stateful class" });
    await expect(button).toHaveClass("consumer-enabled", "bg-secondary", "px-2.5");
    await expect(button).not.toHaveClass("h-7");
    await expect(button).not.toHaveClass("consumer-disabled");
    await waitFor(() => expect(getComputedStyle(button).height).toBe("40px"));
    await userEvent.click(canvas.getByRole("button", { name: "Toggle disabled" }));
    await expect(button).toBeDisabled();
    await expect(button).toHaveClass("consumer-disabled", "bg-secondary", "px-2.5");
    await expect(button).not.toHaveClass("h-7");
    await expect(button).not.toHaveClass("consumer-enabled");
    await waitFor(() => expect(getComputedStyle(button).height).toBe("48px"));
    await userEvent.click(canvas.getByRole("button", { name: "Toggle disabled" }));
    await expect(button).toBeEnabled();
    await expect(button).toHaveClass("consumer-enabled");
    await expect(button).not.toHaveClass("consumer-disabled");
    await waitFor(() => expect(getComputedStyle(button).height).toBe("40px"));
  },
};

export const KeyboardActivation: Story = {
  render: () => {
    const [count, setCount] = useState(0);
    return <Button onClick={() => setCount(count + 1)}>Count {count}</Button>;
  },
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    canvas.getByRole("button", { name: "Count 0" }).focus();
    await userEvent.keyboard("{Enter}");
    await expect(canvas.getByRole("button", { name: "Count 1" })).toHaveFocus();
    await userEvent.keyboard(" ");
    await expect(canvas.getByRole("button", { name: "Count 2" })).toHaveFocus();
  },
};

export const Disabled: Story = {
  args: { disabled: true },
  render: (args) => {
    const [count, setCount] = useState(0);
    return (
      <div className="flex gap-4">
        <Button variant="outline">Before</Button>
        <Button {...args} onClick={() => setCount(count + 1)}>
          Count {count}
        </Button>
        <Button variant="outline">After</Button>
      </div>
    );
  },
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    const disabled = canvas.getByRole("button", { name: "Count 0" });
    await expect(disabled).toBeDisabled();
    canvas.getByRole("button", { name: "Before" }).focus();
    await userEvent.tab();
    await expect(canvas.getByRole("button", { name: "After" })).toHaveFocus();
    await userEvent.keyboard("{Enter} ");
    await expect(disabled).toHaveTextContent("Count 0");
  },
};
