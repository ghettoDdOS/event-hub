import { Alert } from "@eventhub/ui/alert";
import type { Meta, StoryObj } from "@storybook/react-vite";
import { TriangleAlert } from "lucide-react";

const meta = {
  title: "UI/Alert",
  component: Alert,
  args: {
    children: <p>Changes are pending</p>,
  },
} satisfies Meta<typeof Alert>;

export default meta;
type Story = StoryObj<typeof meta>;
export const Default: Story = {};
export const Warning: Story = {
  args: {
    variant: "warning",
    children: (
      <>
        <TriangleAlert aria-hidden="true" />
        <p>Capacity exceeded</p>
      </>
    ),
  },
};
