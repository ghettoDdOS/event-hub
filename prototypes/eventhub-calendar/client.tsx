import { hydrateRoot } from "react-dom/client";

import { App } from "./screen";

const url = new URL(window.location.href);
const root = document.getElementById("root");
if (root) hydrateRoot(root, <App url={url} />);
