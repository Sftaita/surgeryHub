import { describe, it, expect } from "vitest";
import { render, screen } from "@testing-library/react";
import DeclarationReviewNotice from "./DeclarationReviewNotice";

// D-196 (B01-3) — the manager sees, before approving, what the server says the declaration
// reveals; nothing is computed client-side and nothing blocks the approval.
describe("DeclarationReviewNotice", () => {
  it("renders nothing when the declaration reveals nothing", () => {
    const { container } = render(<DeclarationReviewNotice review={{ reasons: [], conflicts: [] }} />);
    expect(container).toBeEmptyDOMElement();
    const { container: none } = render(<DeclarationReviewNotice review={null} />);
    expect(none).toBeEmptyDOMElement();
  });

  it("lists the server reasons and the overlapping missions", () => {
    render(
      <DeclarationReviewNotice
        review={{
          reasons: ["SCHEDULE_CONFLICT"],
          conflicts: [{
            missionId: 812, missionStatus: "ASSIGNED", siteName: "CHIREC – Delta", surgeonName: "Dr Martin",
            startAt: "2027-01-12T08:00:00+01:00", endAt: "2027-01-12T13:00:00+01:00", source: "PERSISTED",
          }],
        }}
      />,
    );

    const notice = screen.getByTestId("declaration-review-notice");
    expect(notice).toHaveTextContent("Conflit d'horaire");
    expect(notice).toHaveTextContent("Mission #812 — CHIREC – Delta, Dr Martin (08:00–13:00)");
    expect(notice).toHaveTextContent("en connaissance de cause");
  });
});
