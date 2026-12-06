import { Table, TableCell, TableHead, TableRowHead } from "@eventhub/ui/table";
import type { Meta, StoryObj } from "@storybook/react-vite";

const meta = {
  title: "UI/Table",
  component: Table,
  args: { label: "Directory" },
  render: (args) => (
    <Table {...args}>
      <thead>
        <tr>
          <TableHead>Name</TableHead>
          <TableHead>Email</TableHead>
        </tr>
      </thead>
      <tbody>
        <tr>
          <TableRowHead>Alex Rivera</TableRowHead>
          <TableCell>alex.rivera@example.test</TableCell>
        </tr>
      </tbody>
    </Table>
  ),
} satisfies Meta<typeof Table>;

export default meta;
type Story = StoryObj<typeof meta>;
export const Default: Story = {};
