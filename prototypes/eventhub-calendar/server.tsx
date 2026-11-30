import { renderToString, renderToStaticMarkup } from "react-dom/server";

import { App, pageData } from "./screen";

export function renderPreview(url: URL) {
  const data = pageData(url);
  const screen = renderToString(<App url={url} />);
  const metadata = renderToStaticMarkup(
    <>
      <title>{data.title}</title>
      <meta name="description" content={data.description} />
    </>,
  );
  return {
    lang: data.lang,
    theme: data.theme,
    font: data.font,
    screen,
    metadata,
    status: data.status,
  };
}
