// Plugin packages are ZIP files. The extension check ignores case, so a
// "Plugin.ZIP" saved by Windows is accepted like "plugin.zip".

/** @param {{ name?: string }|null|undefined} file */
export const isZipFile = (file) => Boolean(file) && /\.zip$/i.test(String(file.name || ''));
