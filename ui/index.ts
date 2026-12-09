// Public barrel for the school-fees UI — reachable from any surface as
// `@school-fees` once `hkm ui sync` has federated it.
//
// The PAGES are deliberately not exported: the admin surface globs
// `plugins/*/admin/Pages/**/*.tsx` and resolves them by component key, so an
// export here would be a second way to reach the same component.
export * from "./admin/lib/types";
export * from "./admin/lib/api";
export * from "./admin/lib/format";
