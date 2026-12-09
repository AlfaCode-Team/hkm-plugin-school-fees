import { Wallet } from "lucide-react";
import { registerFeature, registerModule } from "@pageflow/admin";

/**
 * The fees place in the admin sidebar: the payments ledger, the bin, and the
 * fee grid the four-level precedence is built from.
 *
 * Registered as a FEATURE too, so a school that does not run fees can switch
 * the section off without the nav showing pages that would answer 403.
 */
registerFeature({
  id: "school-fees",
  label: "Frais scolaires",
  description: "Le journal des paiements et la grille des frais",
});

registerModule({
  id: "school-fees",
  sectionLabel: "Frais scolaires",
  order: 45,
  features: ["school-fees"],
  items: [
    {
      id: "school-fees",
      label: "Paiements",
      icon: Wallet,
      path: "/fees/payments",
      parentPath: "/fees/payments",
      children: [
        { id: "fees-payments", label: "Journal", path: "/fees/payments" },
        // The bin is the same page with ?state=trashed, listed so it can be found.
        { id: "fees-payments-bin", label: "Paiements retirés", path: "/fees/payments?state=trashed" },
        { id: "fees-schedule", label: "Grille des frais", path: "/fees/schedule" },
      ],
    },
  ],
});
