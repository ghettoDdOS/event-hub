import { defineConfig } from "oxlint";

export default defineConfig({
  plugins: ["typescript", "react"],
  categories: { correctness: "error" },
  rules: { "no-debugger": "error" },
  overrides: [
    {
      files: ["apps/*/src/*.js"],
      rules: { "no-unused-vars": ["error", { args: "none" }] },
    },
  ],
  ignorePatterns: [".agents/**", ".codex/**"],
});
