import AppIntents
import SwiftUI

@main
struct RelocApp: App {
    @ObservedObject private var viewModel = RelocViewModel.shared
    @ObservedObject private var access = AccessController.shared

    init() {
        RelocAppShortcuts.updateAppShortcutParameters()
    }

    var body: some Scene {
        WindowGroup {
            Group { if access.ready && access.loggedIn { ContentView(viewModel: viewModel, access: access) } else { AccessGateView(access: access) } }
                .tint(RelocTheme.accent)
                .preferredColorScheme(viewModel.appearanceMode.colorScheme)
                .environment(\.locale, viewModel.appLanguage.locale)
                .onOpenURL { url in
                    viewModel.handleIncomingURL(url)
                }
        }
    }
}

struct ContentView: View {
    @ObservedObject var viewModel: RelocViewModel
    @ObservedObject var access: AccessController
    @State private var selectedTab = 0
    @State private var showingAnnouncement = true

    var body: some View {
        TabView(selection: $selectedTab) {
            MapPickerView(viewModel: viewModel, switchToConfig: { selectedTab = 1 })
                .tabItem {
                    Label(L10n.tr("tab.location"), systemImage: "location.north.circle.fill")
                }
                .tag(0)

            ConfigurationView(viewModel: viewModel)
                .tabItem {
                    Label(L10n.tr("tab.settings"), systemImage: "gearshape.fill")
                }
                .tag(1)

            ProtocolLogsView(viewModel: viewModel)
                .tabItem {
                    Label(L10n.tr("tab.logs"), systemImage: "waveform.path.ecg")
                }
                .tag(2)
        }
        .alert(L10n.tr("common.alert.title"), isPresented: Binding(
            get: { viewModel.alertMessage != nil },
            set: { if !$0 { viewModel.alertMessage = nil } }
        )) {
            Button(L10n.tr("common.ok"), role: .cancel) {
                viewModel.alertMessage = nil
            }
        } message: {
            Text(viewModel.alertMessage ?? "")
        }
        .overlay(alignment: .top) {
            if showingAnnouncement, let item = access.announcements.first {
                VStack(alignment: .leading, spacing: 6) {
                    HStack { Text(item.0).font(.headline); Spacer(); Button { showingAnnouncement = false } label: { Image(systemName: "xmark.circle.fill") }.buttonStyle(.plain) }
                    Text(item.1).font(.subheadline).lineLimit(4)
                }.padding(12).background(.regularMaterial).clipShape(RoundedRectangle(cornerRadius: 8)).padding(.horizontal, 12).padding(.top, 8)
            }
        }
    }
}
