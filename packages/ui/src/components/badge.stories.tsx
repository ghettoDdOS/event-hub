import { Badge } from "@eventhub/ui/badge";
import type { Meta, StoryObj } from "@storybook/react-vite";
import { CircleCheckIcon } from "lucide-react";

const meta = {
  title: "UI/Badge",
  component: Badge,
  args: {
    variant: "secondary",
    children: (
      <>
        <CircleCheckIcon aria-hidden="true" /> Available
      </>
    ),
  },
} satisfies Meta<typeof Badge>;
export default meta;
type Story = StoryObj<typeof meta>;
export const Default: Story = {};
export const Outline: Story = { args: { variant: "outline" } };
