export const themes = /** @type {const} */ ({
  signal: {
    name: ["Оранжевый сигнал", "Orange Signal"],
    font: "Unbounded",
    caption: ["Оранжевый и графит", "Orange and graphite"],
  },
  print: {
    name: ["Красный тираж", "Red Print"],
    font: "Dela Gothic One",
    caption: ["Красный и белый", "Red and white"],
  },
  night: {
    name: ["Ночная линия", "Night Circuit"],
    font: "Russo One",
    caption: ["Графит и медный оранжевый", "Graphite and copper orange"],
  },
  cobalt: {
    name: ["Кобальт", "Cobalt"],
    font: "System UI",
    caption: ["Исходный вариант", "Original version"],
  },
  edition: {
    name: ["Красная афиша", "Red Edition"],
    font: "Roboto Flex 151%",
    caption: ["Фотоафиша по мотивам MADS", "A visual programme inspired by MADS"],
  },
});

export const typefaces = /** @type {const} */ ({
  flex: { name: "Roboto Flex 151%", caption: ["Широкий гротеск", "Extra-wide sans"] },
  days: { name: "Days One", caption: ["Широкий, с мягкими углами", "Wide with soft corners"] },
  unbounded: { name: "Unbounded", caption: ["Широкая геометрия", "Wide and geometric"] },
  dela: { name: "Dela Gothic One", caption: ["Плотный плакатный", "Heavy poster type"] },
  russo: { name: "Russo One", caption: ["Компактный инженерный", "Compact and technical"] },
});

export const fontOptions = /** @type {(keyof typeof typefaces)[]} */ (Object.keys(typefaces));

/** @typedef {keyof typeof themes} Theme */

/** @param {Theme} theme */
export function calendarPath(theme) {
  if (theme === "edition") return "/edition/";
  return theme === "cobalt" ? "/calendar/" : `/calendar/${theme}/`;
}

const routes = Object.keys(themes).map((theme) => {
  const id = /** @type {Theme} */ (theme);
  return /** @type {const} */ ([calendarPath(id), id]);
});

/** @param {string} pathname */
export function themeAt(pathname) {
  return routes.find(([path]) => path === pathname)?.[1] ?? null;
}
