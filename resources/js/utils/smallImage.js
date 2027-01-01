// CJ's picture servers send full-size originals (up to 600 KB); ask for a copy near the size shown.
const resizable = /^https?:\/\/(?:(?:oss-)?cf\.cjdropshipping\.com|[\w.-]+\.aliyuncs\.com)\/[^?\s]+\.(?:jpe?g|png|webp)$/i

export const smallImage = (url, width = 600) =>
  resizable.test(url ?? '') ? `${url}?x-oss-process=image/resize,w_${width}/format,webp` : url
