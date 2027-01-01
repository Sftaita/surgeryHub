import * as React from "react";
import {
  Alert, Box, Button, CircularProgress, IconButton, InputAdornment, Menu, MenuItem, Stack, TextField, Typography,
} from "@mui/material";
import AddIcon from "@mui/icons-material/Add";
import SearchOutlinedIcon from "@mui/icons-material/SearchOutlined";
import ViewModuleOutlinedIcon from "@mui/icons-material/ViewModuleOutlined";
import ViewListOutlinedIcon from "@mui/icons-material/ViewListOutlined";
import ViewSidebarOutlinedIcon from "@mui/icons-material/ViewSidebarOutlined";
import MoreHorizIcon from "@mui/icons-material/MoreHoriz";
import ExpandMoreIcon from "@mui/icons-material/ExpandMore";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";

import { fetchSites } from "../../sites/api/sites.api";
import { getSurgeons } from "../../manager-surgeons/api/surgeons.api";
import { getInstrumentists } from "../../manager-instrumentists/api/instrumentists.api";
import {
  getSurgeonPosts, createSurgeonPost, updateSurgeonPost,
  deactivateSurgeonPost, reactivateSurgeonPost, extractErrorV2,
  getFreePosts, createFreePost, updateFreePost,
} from "../api/planningV2.api";
import type { SurgeonSchedulePostV2, SurgeonPostInput, FreeSchedulePostV2, FreePostInput, FreePostImpactV2 } from "../api/planningV2.types";
import { formatLongDate, summarizeRecurrence } from "../api/planningV2.types";
import { useToast } from "../../../ui/toast/useToast";
import { PostCard } from "../components/PostCard";
import { PostFormDialog } from "../components/PostFormDialog";
import type { SearchableOption } from "../components/SearchableSelect";
import { ExceptionsSheet } from "../components/ExceptionsSheet";
import { isEndingSoon } from "../api/endingSoon";
import { PersonAvatar, EmptyAvatar } from "../../../ui/avatar/PersonAvatar";
import { FreePostFormDialog } from "../components/FreePostFormDialog";
import { ConvertToFreePostDialog } from "../components/ConvertToFreePostDialog";
import { FreePostDetail, FREE_POSTS_QUERY_KEY } from "../components/FreePostDetail";
import { planningV2Colors, planningV2Radii, planningV2Shadows } from "../theme/tokens";

type Layout = "split" | "cards" | "rows";
/** D-194 — the two mutually exclusive accordions of the « Postes » tab. */
type Section = "surgeons" | "free";

interface SurgeonGroup {
  id: number;
  label: string;
  posts: SurgeonSchedulePostV2[];
}

export function SurgeonPostsTab() {
  const toast = useToast();
  const qc = useQueryClient();

  const [layout, setLayout] = React.useState<Layout>("split");
  const [selectedSurgeonId, setSelectedSurgeonId] = React.useState<number | null>(null);
  const [sidebarQuery, setSidebarQuery] = React.useState("");

  const [formOpen, setFormOpen] = React.useState(false);
  const [editingPost, setEditingPost] = React.useState<SurgeonSchedulePostV2 | null>(null);
  const [preselectedSurgeonId, setPreselectedSurgeonId] = React.useState<number | null>(null);
  const [showInactive, setShowInactive] = React.useState(false);
  const [convertingPost, setConvertingPost] = React.useState<SurgeonSchedulePostV2 | null>(null);
  const [exceptionsPost, setExceptionsPost] = React.useState<SurgeonSchedulePostV2 | null>(null);

  // D-194 — « Postes libres »: recurring slots without surgeon, listed one by one.
  const [section, setSection] = React.useState<Section>("surgeons");
  const [selectedFreePostId, setSelectedFreePostId] = React.useState<number | null>(null);
  const [freeFormOpen, setFreeFormOpen] = React.useState(false);
  const [editingFreePost, setEditingFreePost] = React.useState<FreeSchedulePostV2 | null>(null);

  const sitesQuery = useQuery({ queryKey: ["sites"], queryFn: fetchSites });
  const surgeonsQuery = useQuery({ queryKey: ["surgeons-list-active"], queryFn: () => getSurgeons({ active: true }) });
  const instrumentistsQuery = useQuery({ queryKey: ["instrumentists-list-active"], queryFn: () => getInstrumentists({ active: true }) });
  const postsQuery = useQuery({
    queryKey: ["planning-v2", "surgeon-posts", "all"],
    queryFn: () => getSurgeonPosts(),
  });
  const freePostsQuery = useQuery({ queryKey: [...FREE_POSTS_QUERY_KEY, "list"], queryFn: () => getFreePosts() });
  const freePosts = freePostsQuery.data?.items ?? [];
  const selectedFreePost = freePosts.find((p) => p.id === selectedFreePostId) ?? null;

  React.useEffect(() => {
    if (selectedFreePostId === null && freePosts.length > 0) setSelectedFreePostId(freePosts[0].id);
  }, [freePosts, selectedFreePostId]);

  function invalidateFreePosts() {
    qc.invalidateQueries({ queryKey: FREE_POSTS_QUERY_KEY });
    qc.invalidateQueries({ queryKey: ["planning-v2", "available-rooms"] });
  }
  const createFreeMutation = useMutation({
    mutationFn: (input: FreePostInput) => createFreePost(input),
    onSuccess: (post) => {
      toast.success(`Poste libre créé · ${post.counters.available} date(s) proposée(s) dans les salles disponibles`);
      invalidateFreePosts(); setFreeFormOpen(false); setSection("free"); setSelectedFreePostId(post.id);
    },
    onError: (err) => toast.error(extractErrorV2(err)),
  });
  const updateFreeMutation = useMutation({
    mutationFn: (input: FreePostInput) => {
      const { siteId: _siteId, ...changes } = input;
      return updateFreePost(editingFreePost!.id, changes);
    },
    onSuccess: (res) => {
      toast.success(`Poste libre mis à jour${describeImpact(res.impact)}`);
      invalidateFreePosts(); setFreeFormOpen(false); setEditingFreePost(null);
    },
    onError: (err) => toast.error(extractErrorV2(err)),
  });
  function openFreePostForm(post: FreeSchedulePostV2 | null) {
    setEditingFreePost(post);
    setFreeFormOpen(true);
  }

  const surgeonOptions: SearchableOption[] = React.useMemo(
    () => (surgeonsQuery.data?.items ?? []).map((s) => ({ id: s.id, label: s.displayName })),
    [surgeonsQuery.data],
  );
  const instrumentistOptions: SearchableOption[] = React.useMemo(
    () => (instrumentistsQuery.data?.items ?? []).map((i) => ({ id: i.id, label: i.displayName })),
    [instrumentistsQuery.data],
  );

  function invalidatePosts() {
    qc.invalidateQueries({ queryKey: ["planning-v2", "surgeon-posts"] });
  }

  const createMutation = useMutation({
    mutationFn: (input: SurgeonPostInput) => createSurgeonPost(input),
    onSuccess: () => { toast.success("Poste créé"); invalidatePosts(); setFormOpen(false); },
    onError: (err) => toast.error(extractErrorV2(err)),
  });
  const updateMutation = useMutation({
    mutationFn: (input: SurgeonPostInput) => updateSurgeonPost(editingPost!.id, input),
    onSuccess: () => { toast.success("Poste mis à jour"); invalidatePosts(); setFormOpen(false); setEditingPost(null); },
    onError: (err) => toast.error(extractErrorV2(err)),
  });
  const toggleActiveMutation = useMutation({
    mutationFn: async (post: SurgeonSchedulePostV2): Promise<void> => {
      if (post.active) await deactivateSurgeonPost(post.id);
      else await reactivateSurgeonPost(post.id);
    },
    onSuccess: (_, post) => { toast.success(post.active ? "Poste désactivé" : "Poste réactivé"); invalidatePosts(); },
    onError: (err) => toast.error(extractErrorV2(err)),
  });

  const groups: SurgeonGroup[] = React.useMemo(() => {
    const map = new Map<number, SurgeonGroup>();
    for (const post of postsQuery.data?.items ?? []) {
      if (!post.active && !showInactive) continue;
      const key = post.surgeon.id;
      const label = post.surgeon.name ?? post.surgeon.email;
      if (!map.has(key)) map.set(key, { id: key, label, posts: [] });
      map.get(key)!.posts.push(post);
    }
    return Array.from(map.values()).sort((a, b) => a.label.localeCompare(b.label));
  }, [postsQuery.data, showInactive]);
  const inactiveCount = (postsQuery.data?.items ?? []).filter((p) => !p.active).length;

  const filteredGroups = React.useMemo(() => {
    if (!sidebarQuery.trim()) return groups;
    const q = sidebarQuery.trim().toLowerCase();
    return groups.filter((g) => g.label.toLowerCase().includes(q));
  }, [groups, sidebarQuery]);

  React.useEffect(() => {
    if (selectedSurgeonId === null && groups.length > 0) {
      setSelectedSurgeonId(groups[0].id);
    }
  }, [groups, selectedSurgeonId]);

  const selectedGroup = groups.find((g) => g.id === selectedSurgeonId) ?? null;

  function openAddFor(surgeonId: number | null) {
    setEditingPost(null);
    setPreselectedSurgeonId(surgeonId);
    setFormOpen(true);
  }

  if (postsQuery.isLoading || surgeonsQuery.isLoading) {
    return <Box sx={{ display: "flex", justifyContent: "center", py: 8 }}><CircularProgress /></Box>;
  }
  if (postsQuery.isError) {
    return <Alert severity="error" action={<Button onClick={() => postsQuery.refetch()}>Réessayer</Button>}>{extractErrorV2(postsQuery.error)}</Alert>;
  }

  // A deactivated post stays reachable, so that it can be reactivated.
  const inactiveToggle = inactiveCount > 0 && (
    <Button size="small" onClick={() => setShowInactive((v) => !v)} sx={{ textTransform: "none", fontSize: 12.5, fontWeight: 600, alignSelf: "flex-start" }}>
      {showInactive ? "Masquer les postes désactivés" : `Afficher les postes désactivés (${inactiveCount})`}
    </Button>
  );

  const layoutSwitcher = (
    <Stack direction="row" spacing={0.5} sx={{ bgcolor: "#F1F4F7", borderRadius: planningV2Radii.button, p: 0.5 }}>
      <LayoutButton icon={<ViewModuleOutlinedIcon fontSize="small" />} active={layout === "cards"} onClick={() => setLayout("cards")} title="Cartes par chirurgien" />
      <LayoutButton icon={<ViewListOutlinedIcon fontSize="small" />} active={layout === "rows"} onClick={() => setLayout("rows")} title="Liste compacte" />
      <LayoutButton icon={<ViewSidebarOutlinedIcon fontSize="small" />} active={layout === "split"} onClick={() => setLayout("split")} title="Vue détaillée" />
    </Stack>
  );

  return (
    <>
      {layout === "split" ? (
        <Stack
          direction={{ xs: "column", md: "row" }}
          sx={{ height: { xs: "auto", md: "calc(100vh - 230px)" }, minHeight: { md: 480 }, mx: { xs: -2, md: -3 }, mt: { xs: -2, md: -3 } }}
        >
          {/* Écran étroit : la liste des chirurgiens passe au-dessus du détail (hauteur bornée). */}
          <Box
            sx={{
              width: { xs: "auto", md: 280 }, maxHeight: { xs: 240, md: "none" }, flex: "none", overflowY: "auto", p: 1.5,
              borderRight: { md: `1px solid ${planningV2Colors.cardBorder}` },
              borderBottom: { xs: `1px solid ${planningV2Colors.cardBorder}`, md: "none" },
            }}
          >
            <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ px: 1, mb: 1 }}>
              <SectionHeader label="Chirurgiens" count={groups.length} expanded={section === "surgeons"} onClick={() => setSection("surgeons")} />
              {layoutSwitcher}
            </Stack>
            {section === "surgeons" && (<>
            <TextField
              size="small" fullWidth placeholder="Rechercher…"
              value={sidebarQuery} onChange={(e) => setSidebarQuery(e.target.value)}
              sx={{ mb: 1, "& .MuiOutlinedInput-root": { borderRadius: planningV2Radii.button, fontSize: 13 } }}
              slotProps={{ input: { startAdornment: <InputAdornment position="start"><SearchOutlinedIcon sx={{ fontSize: 16 }} /></InputAdornment> } }}
            />
            <Stack spacing={0.25}>
              {filteredGroups.map((g) => {
                const endingSoon = g.posts.some((p) => isEndingSoon(p.endDate));
                const selected = g.id === selectedSurgeonId;
                return (
                  <Box
                    key={g.id}
                    component="button"
                    onClick={() => setSelectedSurgeonId(g.id)}
                    sx={{
                      display: "flex", alignItems: "center", gap: 1.25, width: "100%", textAlign: "left",
                      border: "none", background: selected ? planningV2Colors.selectedBg : "transparent",
                      borderRadius: planningV2Radii.button, p: 1, cursor: "pointer", fontFamily: "inherit",
                      "&:hover": { background: selected ? planningV2Colors.selectedBg : "#F8FAFC" },
                    }}
                  >
                    <Box sx={{ position: "relative", flex: "none" }}>
                      <PersonAvatar name={g.label} size="sm" />
                      {endingSoon && (
                        <Box sx={{ position: "absolute", top: -2, right: -2, width: 9, height: 9, borderRadius: "999px", bgcolor: planningV2Colors.warnDot, border: "2px solid #fff" }} />
                      )}
                    </Box>
                    <Box sx={{ minWidth: 0, flex: 1 }}>
                      <Typography noWrap sx={{ fontSize: 13.5, fontWeight: 600, color: planningV2Colors.textTitle }}>{g.label}</Typography>
                      <Typography sx={{ fontSize: 11.5, color: planningV2Colors.textSecondary }}>{g.posts.length} poste{g.posts.length > 1 ? "s" : ""}</Typography>
                    </Box>
                  </Box>
                );
              })}
              {filteredGroups.length === 0 && (
                <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary, textAlign: "center", py: 3 }}>Aucun résultat</Typography>
              )}
            </Stack>
            {inactiveToggle}
            </>)}

            <Box sx={{ px: 1, mt: 1.5, mb: 1 }}>
              <SectionHeader label="Postes libres" count={freePosts.length} expanded={section === "free"} onClick={() => setSection("free")} />
            </Box>
            {section === "free" && (
              <FreePostList posts={freePosts} selectedId={selectedFreePostId} onSelect={setSelectedFreePostId} onAdd={() => openFreePostForm(null)} loading={freePostsQuery.isLoading} />
            )}
          </Box>

          <Box sx={{ flex: 1, minWidth: 0, overflowY: "auto", p: { xs: 2, md: 4 } }}>
            {section === "free" ? (
              selectedFreePost ? (
                <FreePostDetail post={selectedFreePost} onEdit={(p) => openFreePostForm(p)} />
              ) : (
                <EmptyFreePostsState onAdd={() => openFreePostForm(null)} />
              )
            ) : selectedGroup ? (
              <>
                <Stack direction="row" justifyContent="space-between" alignItems="flex-start" flexWrap="wrap" gap={1.5} sx={{ mb: 2.75 }}>
                  <Stack direction="row" spacing={1.75} alignItems="center">
                    <PersonAvatar name={selectedGroup.label} size="lg" />
                    <Box>
                      <Typography sx={{ fontSize: 21, fontWeight: 800, letterSpacing: "-0.02em" }}>{selectedGroup.label}</Typography>
                      <Typography sx={{ fontSize: 13, color: planningV2Colors.textMuted, mt: 0.4 }}>
                        {selectedGroup.posts.length} poste{selectedGroup.posts.length > 1 ? "s" : ""}
                      </Typography>
                    </Box>
                  </Stack>
                  <AddPostButton label={`Ajouter un poste pour ${firstName(selectedGroup.label)}`} onClick={() => openAddFor(selectedGroup.id)} />
                </Stack>
                <Stack spacing={1.5} sx={{ maxWidth: 760 }}>
                  {selectedGroup.posts.map((post) => (
                    <PostCard
                      key={post.id}
                      post={post}
                      variant="split"
                      onEdit={(p) => { setEditingPost(p); setPreselectedSurgeonId(null); setFormOpen(true); }}
                      onToggleActive={(p) => toggleActiveMutation.mutate(p)}
                      onManageExceptions={(p) => setExceptionsPost(p)}
                      onConvert={(p) => setConvertingPost(p)}
                    />
                  ))}
                </Stack>
              </>
            ) : (
              <EmptyPostsState onAdd={() => openAddFor(null)} />
            )}
          </Box>
        </Stack>
      ) : (
        <Stack spacing={3}>
          <Stack direction="row" justifyContent="space-between" alignItems="flex-end" flexWrap="wrap" gap={1.5}>
            <Box>
              <Typography sx={{ fontSize: 22, fontWeight: 800, letterSpacing: "-0.02em" }}>Postes</Typography>
              <Typography sx={{ fontSize: 13.5, color: planningV2Colors.textMuted, mt: 0.5 }}>
                Les postes récurrents, organisés par chirurgien.
              </Typography>
            </Box>
            <Stack direction="row" spacing={1.5} alignItems="center">
              {layoutSwitcher}
              <AddPostButton label="Ajouter un poste" onClick={() => openAddFor(null)} />
            </Stack>
          </Stack>

          <SectionHeader label="Chirurgiens" count={groups.length} expanded={section === "surgeons"} onClick={() => setSection("surgeons")} />
          {section === "surgeons" && inactiveToggle}
          {section !== "surgeons" ? null : groups.length === 0 ? (
            <EmptyPostsState onAdd={() => openAddFor(null)} />
          ) : layout === "cards" ? (
            groups.map((g) => (
              <Box key={g.id}>
                <Stack direction="row" alignItems="center" spacing={1.5} sx={{ mb: 1.5 }}>
                  <PersonAvatar name={g.label} size="md" />
                  <Typography sx={{ fontSize: 15.5, fontWeight: 700 }}>{g.label}</Typography>
                  <Typography sx={{ fontSize: 12, fontWeight: 600, color: planningV2Colors.textMuted, bgcolor: "#F1F4F7", px: 1.25, py: 0.4, borderRadius: planningV2Radii.pill }}>
                    {g.posts.length} poste{g.posts.length > 1 ? "s" : ""}
                  </Typography>
                </Stack>
                <Box sx={{ display: "grid", gridTemplateColumns: "repeat(auto-fill, minmax(min(296px, 100%), 1fr))", gap: 1.75 }}>
                  {g.posts.map((post) => (
                    <PostCard
                      key={post.id}
                      post={post}
                      onEdit={(p) => { setEditingPost(p); setPreselectedSurgeonId(null); setFormOpen(true); }}
                      onToggleActive={(p) => toggleActiveMutation.mutate(p)}
                      onManageExceptions={(p) => setExceptionsPost(p)}
                      onConvert={(p) => setConvertingPost(p)}
                    />
                  ))}
                  <Box
                    component="button"
                    onClick={() => openAddFor(g.id)}
                    sx={{
                      display: "flex", flexDirection: "column", alignItems: "center", justifyContent: "center", gap: 1,
                      minHeight: 150, border: "1.5px dashed #DDE2E8", borderRadius: planningV2Radii.card, background: "transparent",
                      cursor: "pointer", color: planningV2Colors.textSecondary, fontFamily: "inherit", fontSize: 12.5, fontWeight: 600,
                      "&:hover": { borderColor: planningV2Colors.brand, color: planningV2Colors.brand, background: "#fff" },
                    }}
                  >
                    <AddIcon fontSize="small" />
                    Ajouter un poste
                  </Box>
                </Box>
              </Box>
            ))
          ) : (
            groups.map((g) => (
              <Box key={g.id}>
                <Stack direction="row" alignItems="center" spacing={1.5} sx={{ mb: 1.25 }}>
                  <PersonAvatar name={g.label} size="md" />
                  <Typography sx={{ fontSize: 15.5, fontWeight: 700 }}>{g.label}</Typography>
                  <Typography sx={{ fontSize: 12, fontWeight: 600, color: planningV2Colors.textMuted, bgcolor: "#F1F4F7", px: 1.25, py: 0.4, borderRadius: planningV2Radii.pill }}>
                    {g.posts.length} poste{g.posts.length > 1 ? "s" : ""}
                  </Typography>
                </Stack>
                <Box sx={{ bgcolor: "#fff", border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: planningV2Radii.card, overflowX: "auto", overflowY: "hidden", boxShadow: planningV2Shadows.card }}>
                  {g.posts.map((post, idx) => (
                    <PostRow
                      key={post.id}
                      post={post}
                      divider={idx < g.posts.length - 1}
                      onEdit={(p) => { setEditingPost(p); setPreselectedSurgeonId(null); setFormOpen(true); }}
                      onToggleActive={(p) => toggleActiveMutation.mutate(p)}
                      onManageExceptions={(p) => setExceptionsPost(p)}
                      onConvert={(p) => setConvertingPost(p)}
                    />
                  ))}
                </Box>
              </Box>
            ))
          )}

          <SectionHeader label="Postes libres" count={freePosts.length} expanded={section === "free"} onClick={() => setSection("free")} />
          {section === "free" && (
            <Stack direction={{ xs: "column", md: "row" }} spacing={3} alignItems="flex-start">
              <Box sx={{ width: { xs: "100%", md: 280 }, flex: "none" }}>
                <FreePostList posts={freePosts} selectedId={selectedFreePostId} onSelect={setSelectedFreePostId} onAdd={() => openFreePostForm(null)} loading={freePostsQuery.isLoading} />
              </Box>
              <Box sx={{ flex: 1, minWidth: 0 }}>
                {selectedFreePost
                  ? <FreePostDetail post={selectedFreePost} onEdit={(p) => openFreePostForm(p)} />
                  : <EmptyFreePostsState onAdd={() => openFreePostForm(null)} />}
              </Box>
            </Stack>
          )}
        </Stack>
      )}

      <PostFormDialog
        open={formOpen}
        onClose={() => { setFormOpen(false); setEditingPost(null); setPreselectedSurgeonId(null); }}
        onSubmit={(input) => (editingPost ? updateMutation.mutate(input) : createMutation.mutate(input))}
        submitting={createMutation.isPending || updateMutation.isPending}
        sites={sitesQuery.data ?? []}
        surgeons={surgeonOptions}
        instrumentists={instrumentistOptions}
        editingPost={editingPost}
        preselectedSurgeonId={preselectedSurgeonId}
      />

      <FreePostFormDialog
        open={freeFormOpen}
        onClose={() => { setFreeFormOpen(false); setEditingFreePost(null); }}
        onSubmit={(input) => (editingFreePost ? updateFreeMutation.mutate(input) : createFreeMutation.mutate(input))}
        submitting={createFreeMutation.isPending || updateFreeMutation.isPending}
        sites={sitesQuery.data ?? []}
        editingPost={editingFreePost}
      />

      <ConvertToFreePostDialog
        post={convertingPost}
        onClose={() => setConvertingPost(null)}
        onConverted={(free) => {
          toast.success(`Poste libre créé à partir du ${formatLongDate(free.startDate)} · ${free.counters.available} date(s) proposée(s)`);
          setConvertingPost(null);
          invalidatePosts(); invalidateFreePosts(); setSection("free"); setSelectedFreePostId(free.id);
        }}
      />

      <ExceptionsSheet
        open={!!exceptionsPost}
        onClose={() => setExceptionsPost(null)}
        post={exceptionsPost}
        instrumentists={instrumentistOptions}
      />
    </>
  );
}

function LayoutButton({ icon, active, onClick, title }: { icon: React.ReactNode; active: boolean; onClick: () => void; title: string }) {
  return (
    <IconButton
      size="small" onClick={onClick} title={title}
      sx={{
        borderRadius: "8px", color: active ? planningV2Colors.textTitle : planningV2Colors.textSecondary,
        bgcolor: active ? "#fff" : "transparent", boxShadow: active ? "0 1px 2px rgba(22,32,43,.08)" : "none",
      }}
    >
      {icon}
    </IconButton>
  );
}

function AddPostButton({ label, onClick }: { label: string; onClick: () => void }) {
  return (
    <Button
      variant="contained" disableElevation startIcon={<AddIcon />} onClick={onClick}
      sx={{
        height: 38, px: 2, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600, fontSize: 13,
        bgcolor: planningV2Colors.brand, boxShadow: planningV2Shadows.button,
        "&:hover": { bgcolor: planningV2Colors.brandHover },
      }}
    >
      {label}
    </Button>
  );
}

function EmptyPostsState({ onAdd }: { onAdd: () => void }) {
  return (
    <Box sx={{ bgcolor: "#fff", border: "1px dashed #DDE2E8", borderRadius: planningV2Radii.cardLg, p: 7, textAlign: "center" }}>
      <Typography sx={{ fontSize: 15, fontWeight: 700, mb: 1 }}>Aucun poste pour le moment</Typography>
      <Typography sx={{ fontSize: 13, color: planningV2Colors.textMuted, mb: 2.5 }}>
        Créez le premier poste récurrent pour commencer à générer le planning.
      </Typography>
      <Button
        variant="contained" disableElevation startIcon={<AddIcon />} onClick={onAdd}
        sx={{ bgcolor: planningV2Colors.brand, textTransform: "none", fontWeight: 600, "&:hover": { bgcolor: planningV2Colors.brandHover } }}
      >
        Créer le premier poste
      </Button>
    </Box>
  );
}

function PostRow({
  post, divider, onEdit, onToggleActive, onManageExceptions, onConvert,
}: {
  post: SurgeonSchedulePostV2; divider: boolean;
  onEdit: (p: SurgeonSchedulePostV2) => void; onToggleActive: (p: SurgeonSchedulePostV2) => void;
  onManageExceptions: (p: SurgeonSchedulePostV2) => void; onConvert: (p: SurgeonSchedulePostV2) => void;
}) {
  const [menuAnchor, setMenuAnchor] = React.useState<HTMLElement | null>(null);
  const PERIOD_LABELS: Record<string, string> = { MATIN: "Matin", APRES_MIDI: "Après-midi", JOURNEE: "Journée" };
  return (
    <Stack
      direction="row" alignItems="center" spacing={1.5}
      sx={{ minWidth: 720, px: 2.25, py: 1.5, borderBottom: divider ? `1px solid ${planningV2Colors.divider}` : "none", opacity: post.active ? 1 : 0.55 }}
    >
      <Box sx={{ width: 3, height: 30, borderRadius: "999px", flex: "none", bgcolor: post.type === "BLOCK" ? planningV2Colors.infoFg : "#7C4FCC" }} />
      <Typography sx={{ width: 120, flex: "none", fontSize: 13.5, fontWeight: 700 }} noWrap>{post.site.name}</Typography>
      <Box sx={{ width: 150, flex: "none", fontSize: 12.5, color: planningV2Colors.textStrong }}>
        <Typography component="span" sx={{ fontWeight: 600, fontSize: 12.5 }}>{PERIOD_LABELS[post.period]}</Typography>
      </Box>
      {/* D-197 — explicit rotation wording and the next occurrence computed by the server. */}
      <Typography sx={{ flex: 1, fontSize: 12.5, color: planningV2Colors.textBody, minWidth: 0 }} noWrap>
        {summarizeRecurrence(post.recurrence)}
        {post.active && post.nextOccurrence && (
          <Typography component="span" sx={{ fontSize: 12, color: planningV2Colors.textSecondary }}>
            {` · prochaine : ${formatLongDate(post.nextOccurrence)}`}
          </Typography>
        )}
      </Typography>
      <Stack direction="row" alignItems="center" spacing={0.75} sx={{ width: 150, flex: "none" }}>
        {post.instrumentist ? (
          <Typography noWrap sx={{ fontSize: 12.5, fontWeight: 600 }}>{post.instrumentist.name ?? post.instrumentist.email}</Typography>
        ) : (
          <Typography sx={{ fontSize: 11.5, fontWeight: 700, color: planningV2Colors.warnFg }}>À assigner</Typography>
        )}
      </Stack>
      <Button size="small" onClick={() => onManageExceptions(post)} sx={{ textTransform: "none", fontSize: 12, fontWeight: 700, color: planningV2Colors.textSecondary }}>
        Exceptions
      </Button>
      <IconButton size="small" aria-label="Actions du poste" onClick={(e) => setMenuAnchor(e.currentTarget)}><MoreHorizIcon fontSize="small" /></IconButton>
      {menuAnchor && (
        <RowMenu anchor={menuAnchor} onClose={() => setMenuAnchor(null)} post={post} onEdit={onEdit} onToggleActive={onToggleActive} onConvert={onConvert} />
      )}
    </Stack>
  );
}

function RowMenu({
  anchor, onClose, post, onEdit, onToggleActive, onConvert,
}: {
  anchor: HTMLElement; onClose: () => void; post: SurgeonSchedulePostV2;
  onEdit: (p: SurgeonSchedulePostV2) => void; onToggleActive: (p: SurgeonSchedulePostV2) => void;
  onConvert: (p: SurgeonSchedulePostV2) => void;
}) {
  return (
    <Menu anchorEl={anchor} open onClose={onClose}>
      <MenuItem onClick={() => { onClose(); onEdit(post); }}>Modifier</MenuItem>
      <MenuItem onClick={() => { onClose(); onToggleActive(post); }}>{post.active ? "Désactiver" : "Réactiver"}</MenuItem>
      {post.active && post.type === "BLOCK" && <MenuItem onClick={() => { onClose(); onConvert(post); }}>Convertir en poste libre…</MenuItem>}
    </Menu>
  );
}

function firstName(fullName: string): string {
  return fullName.split(" ")[0] || fullName;
}

/** D-194 — header of one of the two mutually exclusive accordions (« Chirurgiens » / « Postes libres »). */
function SectionHeader({ label, count, expanded, onClick }: { label: string; count: number; expanded: boolean; onClick: () => void }) {
  return (
    <Box
      component="button" type="button" onClick={onClick} aria-expanded={expanded}
      sx={{
        display: "flex", alignItems: "center", gap: 0.5, border: "none", background: "transparent", p: 0, cursor: "pointer",
        fontFamily: "inherit", fontSize: 11, fontWeight: 700, letterSpacing: "0.06em", textTransform: "uppercase",
        color: expanded ? planningV2Colors.textTitle : planningV2Colors.textSecondary,
      }}
    >
      <ExpandMoreIcon sx={{ fontSize: 16, transform: expanded ? "none" : "rotate(-90deg)", transition: "transform .15s" }} />
      {label} · {count}
    </Box>
  );
}

function FreePostList({ posts, selectedId, onSelect, onAdd, loading }: {
  posts: FreeSchedulePostV2[]; selectedId: number | null; onSelect: (id: number) => void; onAdd: () => void; loading: boolean;
}) {
  return (
    <Stack spacing={0.25}>
      <Button size="small" startIcon={<AddIcon />} onClick={onAdd} sx={{ justifyContent: "flex-start", textTransform: "none", fontWeight: 600, mb: 0.5 }}>
        Ajouter un poste libre
      </Button>
      {loading && <Box sx={{ display: "flex", justifyContent: "center", py: 2 }}><CircularProgress size={18} /></Box>}
      {posts.map((p) => {
        const selected = p.id === selectedId;
        return (
          <Box
            key={p.id} component="button" type="button" onClick={() => onSelect(p.id)} data-testid={`free-post-item-${p.id}`}
            sx={{
              display: "flex", alignItems: "center", gap: 1.25, width: "100%", textAlign: "left",
              border: "none", background: selected ? planningV2Colors.selectedBg : "transparent", opacity: p.status === "ACTIVE" ? 1 : 0.55,
              borderRadius: planningV2Radii.button, p: 1, cursor: "pointer", fontFamily: "inherit",
              "&:hover": { background: selected ? planningV2Colors.selectedBg : "#F8FAFC" },
            }}
          >
            <EmptyAvatar size={32} />
            <Box sx={{ minWidth: 0, flex: 1 }}>
              <Typography noWrap sx={{ fontSize: 13.5, fontWeight: 600, color: planningV2Colors.textTitle }}>{p.title}</Typography>
              <Typography noWrap sx={{ fontSize: 11.5, color: planningV2Colors.textSecondary }}>
                {p.status === "ACTIVE"
                  ? `${p.counters.available} disponible${p.counters.available > 1 ? "s" : ""} · ${p.counters.reserved} réservée${p.counters.reserved > 1 ? "s" : ""}`
                  : "Inactif"}
              </Typography>
            </Box>
          </Box>
        );
      })}
      {!loading && posts.length === 0 && (
        <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary, textAlign: "center", py: 2 }}>Aucun poste libre</Typography>
      )}
    </Stack>
  );
}

function EmptyFreePostsState({ onAdd }: { onAdd: () => void }) {
  return (
    <Box sx={{ bgcolor: "#fff", border: "1px dashed #DDE2E8", borderRadius: planningV2Radii.cardLg, p: 7, textAlign: "center" }}>
      <Typography sx={{ fontSize: 15, fontWeight: 700, mb: 1 }}>Aucun poste libre</Typography>
      <Typography sx={{ fontSize: 13, color: planningV2Colors.textMuted, mb: 2.5 }}>
        Un poste libre est un créneau récurrent sans chirurgien : ses dates sont proposées dans « Salles disponibles ».
      </Typography>
      <Button
        variant="contained" disableElevation startIcon={<AddIcon />} onClick={onAdd}
        sx={{ bgcolor: planningV2Colors.brand, textTransform: "none", fontWeight: 600, "&:hover": { bgcolor: planningV2Colors.brandHover } }}
      >
        Ajouter un poste libre
      </Button>
    </Box>
  );
}

function describeImpact(impact: FreePostImpactV2): string {
  const parts = [
    impact.created ? `${impact.created} date(s) ajoutée(s)` : null,
    impact.withdrawn ? `${impact.withdrawn} retirée(s)` : null,
    impact.restored ? `${impact.restored} remise(s) à disposition` : null,
    impact.retimed ? `${impact.retimed} aux nouveaux horaires` : null,
    impact.reservedKept.length ? `${impact.reservedKept.length} réservation(s) conservée(s)` : null,
  ].filter(Boolean);
  return parts.length ? ` · ${parts.join(" · ")}` : "";
}
