import { activity } from "./activity";
import { common } from "./common";
import { pages } from "./pages";
import { period } from "./period";
import { payroll } from "./payroll";
import { payAuto } from "./payAuto";
import { products } from "./products";
import { sales } from "./sales";
import type { Strings } from "./types";

const ALL: Strings = { ...activity, ...common, ...pages, ...payroll, ...payAuto, ...period, ...products, ...sales };

/** The texts of one language, 0 = English, 1 = French, 2 = Arabic. */
export const extra = (i: 0 | 1 | 2): Record<string, string> =>
  Object.fromEntries(Object.entries(ALL).map(([k, v]) => [k, v[i]]));
