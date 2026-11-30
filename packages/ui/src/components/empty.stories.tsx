import { Button } from "@eventhub/ui/button";
import { Empty, EmptyDescription, EmptyTitle } from "@eventhub/ui/empty";
import type { Meta, StoryObj } from "@storybook/react-vite";

const meta = {
  title: "UI/Empty",
  component: Empty,
  render: () => (
    <Empty>
      <EmptyTitle>No matching events</EmptyTitle>
      <EmptyDescription>Try another city or date.</EmptyDescription>
      <Button variant="outline">Reset filters</Button>
    </Empty>
  ),
} satisfies Meta<typeof Empty>;
export default meta;
type Story = StoryObj<typeof meta>;
export const Default: Story = {};
