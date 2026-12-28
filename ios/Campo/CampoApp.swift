import SwiftUI
import WebKit
import PhotosUI
import ImageIO

@main
struct CampoApp: App {
    @StateObject private var web = CampoWeb()

    var body: some Scene {
        WindowGroup {
            CampoBrowser(web: web)
                .tint(Color("CampoGreen"))
        }
    }
}

struct CampoBrowser: View {
    @ObservedObject var web: CampoWeb
    @State private var menu = false
    @State private var agenda = false
    @State private var logo = FarmLogo.load()

    private var brand: some View {
        HStack(spacing: 9) {
            Image(uiImage: logo).resizable().scaledToFit().frame(width: 36, height: 36)
            Text("La Tranquera").font(.headline).lineLimit(1)
        }
    }

    var body: some View {
        VStack(spacing: 0) {
            if web.needsLogin && !web.loading && !web.failed {
                brand.padding(.vertical, 12)
            }
            WebPage(web: web)
                .overlay {
                    if web.needsLogin && !web.loading && !web.failed {
                        FaceLogin(web: web)
                    } else if web.failed {
                        ContentUnavailableView {
                            Label("No se pudo abrir Campo", systemImage: "wifi.exclamationmark")
                        } description: {
                            Text("Revisá tu conexión a Internet.")
                        } actions: {
                            Button("Reintentar") { web.reload() }.buttonStyle(.borderedProminent)
                        }
                        .background(Color(uiColor: .systemBackground))
                    } else if web.loading {
                        ProgressView().padding().background(.regularMaterial, in: Capsule())
                    }
                }
                .safeAreaInset(edge: .bottom, spacing: 0) {
                    if !web.account.isEmpty {
                        HStack(spacing: 0) {
                            shortcut("Tablero", "square.grid.2x2", "dashboard")
                            shortcut("Reservas", "shippingbox", "animalSales")
                            shortcut("Caja", "wallet.pass", "cash")
                            item("Agenda", "calendar", false) { agenda = true }
                            item("Menú", "line.3.horizontal", !["dashboard", "animalSales", "cash"].contains(web.section)) {
                                menu = true
                            }
                        }
                        .padding(.horizontal, 5).padding(.vertical, 5)
                        .background(.bar)
                        .overlay(alignment: .top) { Divider() }
                        .disabled(web.dialogOpen)
                    }
                }
        }
        .sheet(isPresented: $agenda) { AgendaView(web: web) }
        .sheet(isPresented: $menu) { FarmMenu(web: web, logo: $logo) }
        .sheet(item: $web.file) { file in
            ShareFile(url: file.url)
        }
        .alert("Face ID", isPresented: Binding(
            get: { !web.loginMessage.isEmpty },
            set: { if !$0 { web.loginMessage = "" } }
        )) {
            Button("Aceptar") { web.loginMessage = "" }
        } message: {
            Text(web.loginMessage)
        }
        .alert("Descarga", isPresented: $web.downloadFailed) {
            Button("Aceptar", role: .cancel) {}
        } message: {
            Text("No se pudo descargar el informe. Volvé a intentarlo.")
        }
    }

    private func shortcut(_ title: String, _ symbol: String, _ key: String) -> some View {
        item(title, symbol, web.section == key) { web.navigate(key) }
    }

    private func item(_ title: String, _ symbol: String, _ active: Bool, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            VStack(spacing: 4) {
                Image(systemName: symbol).font(.system(size: 20, weight: .medium))
                Text(title).font(.caption2.weight(.semibold)).lineLimit(1).minimumScaleFactor(0.75)
            }
            .frame(maxWidth: .infinity, minHeight: 52)
            .foregroundStyle(active ? Color("CampoGreen") : Color.secondary)
            .background(active ? Color("CampoGreen").opacity(0.12) : Color.clear, in: RoundedRectangle(cornerRadius: 14))
            .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .accessibilityAddTraits(active ? .isSelected : [])
    }
}

private struct FarmMenu: View {
    @ObservedObject var web: CampoWeb
    @Binding var logo: UIImage
    @Environment(\.dismiss) private var dismiss
    @State private var selection: PhotosPickerItem?
    @State private var error = false
    @State private var logout = false

    var body: some View {
        NavigationStack {
            List {
                Section {
                    HStack(spacing: 16) {
                        Image(uiImage: logo).resizable().scaledToFit().frame(width: 68, height: 68)
                        VStack(alignment: .leading, spacing: 4) {
                            Text("La Tranquera").font(.title3.bold())
                            Text(web.account).foregroundStyle(.secondary)
                        }
                    }
                    .padding(.vertical, 6)
                }
                Section("Granja") {
                    row("Animales", "pawprint", "animals")
                    row("Alimentos", "leaf", "forage")
                    row("Rifas y sorteos", "ticket", "raffles")
                }
                Section("Administración") {
                    row("Movimientos", "arrow.left.arrow.right", "history")
                    row("Aportes", "person.2", "contributions")
                    row("Actividad", "clock.arrow.circlepath", "activity")
                    row("Configuración", "gearshape", "settings")
                    if web.admin { row("Usuarios", "person.crop.circle", "users") }
                }
                Section("Personalización") {
                    PhotosPicker(selection: $selection, matching: .images) {
                        Label("Cambiar logo", systemImage: "photo")
                    }
                    if FileManager.default.fileExists(atPath: FarmLogo.url.path) {
                        Button("Restaurar logo de La Tranquera", systemImage: "arrow.uturn.backward") {
                            do {
                                try FileManager.default.removeItem(at: FarmLogo.url)
                                logo = FarmLogo.load()
                            } catch { self.error = true }
                        }
                    }
                }
                Section("Cuenta") {
                    if web.faceUser != nil {
                        Button("Desactivar Face ID", systemImage: "faceid") {
                            web.forgetFaceID()
                            dismiss()
                        }
                    }
                    Button("Recargar", systemImage: "arrow.clockwise") {
                        dismiss()
                        web.reload()
                    }
                    row("Cambiar contraseña", "key", "change-password")
                    Button(role: .destructive) { logout = true } label: {
                        Label("Cerrar sesión", systemImage: "rectangle.portrait.and.arrow.right")
                    }
                }
            }
            .navigationTitle("Menú")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { Button("Listo") { dismiss() } }
            .confirmationDialog("¿Cerrar sesión en Campo?", isPresented: $logout, titleVisibility: .visible) {
                Button("Cerrar sesión", role: .destructive) { open("logout") }
            }
            .alert("No se pudo actualizar el logo", isPresented: $error) {
                Button("Aceptar", role: .cancel) {}
            }
            .task(id: selection) {
                guard let selection else { return }
                do {
                    guard let data = try await selection.loadTransferable(type: Data.self) else {
                        error = true
                        return
                    }
                    try Task.checkCancellation()
                    logo = try FarmLogo.save(data)
                } catch is CancellationError { return }
                catch { self.error = true }
            }
        }
    }

    private func open(_ key: String) {
        dismiss()
        web.navigate(key)
    }

    private func row(_ title: String, _ icon: String, _ key: String) -> some View {
        Button { open(key) } label: {
            HStack {
                Label(title, systemImage: icon).foregroundStyle(.primary)
                Spacer()
                Image(systemName: web.section == key ? "checkmark" : "chevron.right")
                    .font(.caption.bold()).foregroundStyle(.secondary)
            }
            .frame(minHeight: 32).contentShape(Rectangle())
        }
    }
}

private enum FarmLogo {
    static let url = URL.applicationSupportDirectory.appendingPathComponent("farm-logo.png")

    static func load() -> UIImage {
        UIImage(contentsOfFile: url.path) ?? UIImage(named: "Brand") ?? UIImage()
    }

    static func save(_ data: Data) throws -> UIImage {
        let options: [CFString: Any] = [
            kCGImageSourceCreateThumbnailFromImageAlways: true,
            kCGImageSourceCreateThumbnailWithTransform: true,
            kCGImageSourceThumbnailMaxPixelSize: 512
        ]
        guard let source = CGImageSourceCreateWithData(data as CFData, nil),
              let thumbnail = CGImageSourceCreateThumbnailAtIndex(source, 0, options as CFDictionary) else {
            throw CocoaError(.fileReadCorruptFile)
        }
        let image = UIImage(cgImage: thumbnail)
        guard let png = image.pngData() else { throw CocoaError(.fileWriteUnknown) }
        try FileManager.default.createDirectory(at: url.deletingLastPathComponent(), withIntermediateDirectories: true)
        try png.write(to: url, options: .atomic)
        return image
    }
}

struct WebPage: UIViewRepresentable {
    let web: CampoWeb

    func makeUIView(context: Context) -> WKWebView { web.page }
    func updateUIView(_ view: WKWebView, context: Context) {}
}

struct ShareFile: UIViewControllerRepresentable {
    let url: URL

    func makeUIViewController(context: Context) -> UIActivityViewController {
        UIActivityViewController(activityItems: [url], applicationActivities: nil)
    }

    func updateUIViewController(_ controller: UIActivityViewController, context: Context) {}
}
