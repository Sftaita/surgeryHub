import { apiClient } from "../../../api/apiClient";

export async function downloadDocumentPdf(path: string): Promise<void> {
  const res = await apiClient.get(path, { responseType: "blob", timeout: 60_000 });
  const name = /filename="?([^";]+)"?/.exec(String(res.headers?.["content-disposition"] ?? ""))?.[1] ?? "document.pdf";
  const url = URL.createObjectURL(res.data as Blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = name;
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
}
