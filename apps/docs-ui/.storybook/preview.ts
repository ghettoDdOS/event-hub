import type { Preview } from "@storybook/react-vite";

import "@eventhub/ui/styles.css";

const preview: Preview = {
  tags: ["autodocs"],
  parameters: { a11y: { test: "error" } },
};

export default preview;
