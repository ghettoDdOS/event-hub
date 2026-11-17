import type { Meta, StoryObj } from "@storybook/react-vite";
import { expect, within } from "storybook/test";

import { Separator } from "./separator";

const meta = {
  title: "UI/Separator",
  component: Separator,
} satisfies Meta<typeof Separator>;
export default meta;
type Story = StoryObj<typeof meta>;

export const HorizontalDimensions: Story = {
  render: () => (
    <div style={{ display: "flex", flexDirection: "column", alignItems: "flex-start", width: 240 }}>
      <Separator aria-label="Section boundary" />
    </div>
  ),
  play: async ({ canvasElement }) => {
    const separator = within(canvasElement).getByRole("separator", { name: "Section boundary" });
    await expect(separator).toHaveAttribute("data-orientation", "horizontal");
    await expect(separator).toHaveAttribute("aria-orientation", "horizontal");
    await expect(separator.getBoundingClientRect().height).toBe(1);
    await expect(separator.getBoundingClientRect().width).toBe(240);
  },
};

export const VerticalDimensions: Story = {
  render: () => (
    <div style={{ display: "flex", alignItems: "flex-start", width: 240, height: 80 }}>
      <Separator orientation="vertical" aria-label="Column boundary" />
    </div>
  ),
  play: async ({ canvasElement }) => {
    const separator = within(canvasElement).getByRole("separator", { name: "Column boundary" });
    await expect(separator).toHaveAttribute("data-orientation", "vertical");
    await expect(separator).toHaveAttribute("aria-orientation", "vertical");
    await expect(separator.getBoundingClientRect().width).toBe(1);
    await expect(separator.getBoundingClientRect().height).toBe(80);
  },
};
