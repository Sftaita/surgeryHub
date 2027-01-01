import { apiClient } from "../../api/apiClient";

export type PreassignmentStatus = "PENDING" | "ACCEPTED" | "REFUSED" | "ENDED" | "CONVERTED";

/** D-194 (lot 04) — a conditional commitment on one date of a free post. Everything shown comes from the server. */
export interface MyPreassignment {
  id: number;
  offerRef: string;
  status: PreassignmentStatus;
  title: string | null;
  site: { id: number; name: string };
  date: string;
  startTime: string | null;
  endTime: string | null;
  respondBy: string;
  /** Without a reservation, she is released on that day. */
  releaseOn: string;
  /** Last day on which she can withdraw alone. */
  withdrawUntil: string;
  missionId: number | null;
  allowedActions: { answer: boolean; withdraw: boolean };
}

export interface PreassignmentAnswer {
  done: number[];
  rejected: Array<{ id: number; message: string }>;
}

export const MY_PREASSIGNMENTS_KEY = ["my-preassignments"] as const;

export async function fetchMyPreassignments(): Promise<MyPreassignment[]> {
  return (await apiClient.get("/api/me/free-post-preassignments")).data.items;
}

export async function answerPreassignments(ids: number[], accept: boolean): Promise<PreassignmentAnswer> {
  return (await apiClient.post(`/api/me/free-post-preassignments/${accept ? "accept" : "refuse"}`, { ids })).data;
}

export async function withdrawPreassignment(id: number): Promise<void> {
  await apiClient.post(`/api/me/free-post-preassignments/${id}/withdraw`);
}
