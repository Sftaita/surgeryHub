import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { renderHook, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { expect, it, vi } from "vitest";
import { fetchRosterEligibility } from "./planningV2.api";
import { useRosterEligibility } from "./useRosterEligibility";

vi.mock("./planningV2.api", () => ({ fetchRosterEligibility: vi.fn().mockResolvedValue({ groups: [] }) }));

it("asks for eligibility only once the hours are in order (recipe E-04)", async () => {
  const wrapper = ({ children }: { children: ReactNode }) => <QueryClientProvider client={new QueryClient()}>{children}</QueryClientProvider>;
  const slot = { siteId: 1, date: "2027-03-01", startTime: "13:00" };
  const { rerender } = renderHook(({ endTime }) => useRosterEligibility({ ...slot, endTime }, "STRICT_ASSIGNMENT"), { wrapper, initialProps: { endTime: "13:00" } });
  rerender({ endTime: "12:00" });
  expect(fetchRosterEligibility).not.toHaveBeenCalled();
  rerender({ endTime: "18:00" });
  await waitFor(() => expect(fetchRosterEligibility).toHaveBeenCalledTimes(1));
});
