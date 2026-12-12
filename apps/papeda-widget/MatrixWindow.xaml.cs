using Microsoft.Web.WebView2.Core;
using Microsoft.Win32;
using System;
using System.IO;
using System.Reflection;
using System.Security;
using System.Windows;

namespace PapedaWidget
{
    public partial class MatrixWindow : Window
    {
        private const string StartupKey = @"Software\Microsoft\Windows\CurrentVersion\Run";
        private const string StartupName = "PapedaMatriksWidget";
        private readonly Uri startUrl;
        private readonly bool testMode;
        private readonly string startupCommand = "\"" + Assembly.GetExecutingAssembly().Location + "\" --startup";

        public MatrixWindow(Uri startUrl, bool automaticLaunch, bool testMode)
        {
            this.startUrl = startUrl;
            this.testMode = testMode;
            InitializeComponent();

            ShowActivated = !automaticLaunch;
            var desktop = SystemParameters.WorkArea;
            Width = Math.Min(Width, desktop.Width);
            Height = Math.Min(Height, desktop.Height);
            Left = Math.Max(desktop.Left, desktop.Right - Width - 20);
            Top = Math.Max(desktop.Top, desktop.Bottom - Height - 20);

            if (testMode)
            {
                StartWithWindows.Visibility = Visibility.Collapsed;
            }
            else
            {
                using var key = Registry.CurrentUser.OpenSubKey(StartupKey);
                StartWithWindows.IsChecked = string.Equals(key?.GetValue(StartupName) as string, startupCommand,
                    StringComparison.OrdinalIgnoreCase);
            }
        }

        private async void InitializeWidget(object sender, RoutedEventArgs args)
        {
            Loaded -= InitializeWidget;
            try
            {
                var profile = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
                    "PAPEDA", testMode ? "WidgetProfileTest" : "WidgetProfile");
                var environment = await CoreWebView2Environment.CreateAsync(userDataFolder: profile);
                await MatrixWebView.EnsureCoreWebView2Async(environment);

                var browser = MatrixWebView.CoreWebView2;
                browser.Settings.AreHostObjectsAllowed = false;
                browser.Settings.IsWebMessageEnabled = false;
                browser.Settings.IsPasswordAutosaveEnabled = false;
                browser.NavigationStarting += (_, navigation) =>
                {
                    if (!Uri.TryCreate(navigation.Uri, UriKind.Absolute, out var destination)
                        || destination.GetLeftPart(UriPartial.Authority) != startUrl.GetLeftPart(UriPartial.Authority))
                    {
                        navigation.Cancel = true;
                        StatusText.Text = "Widget membuka halaman PAPEDA pada alamat yang terdaftar.";
                    }
                };
                browser.NewWindowRequested += (_, popup) => popup.Handled = true;
                browser.DownloadStarting += (_, download) => download.Cancel = true;
                browser.NavigationCompleted += (_, navigation) =>
                {
                    StatusText.Text = navigation.HttpStatusCode == 404
                        ? "Halaman widget belum tersedia di server PAPEDA."
                        : navigation.IsSuccess && navigation.HttpStatusCode < 400
                            ? ""
                            : "PAPEDA belum dapat dimuat. Klik Segarkan untuk mencoba kembali.";
                };
                ReloadButton.IsEnabled = true;
                browser.Navigate(startUrl.AbsoluteUri);
            }
            catch (WebView2RuntimeNotFoundException)
            {
                StatusText.Text = "Microsoft Edge WebView2 Runtime diperlukan untuk membuka widget.";
            }
            catch (Exception)
            {
                StatusText.Text = "Widget tidak dapat memulai tampilan PAPEDA. Tutup lalu buka kembali widget.";
            }
        }

        private void ReloadMatrix(object sender, RoutedEventArgs args)
        {
            StatusText.Text = "Memuat PAPEDA…";
            MatrixWebView.CoreWebView2.Navigate(startUrl.AbsoluteUri);
        }

        private void ChangeStartup(object sender, RoutedEventArgs args)
        {
            var enabled = StartWithWindows.IsChecked == true;
            try
            {
                using var key = Registry.CurrentUser.CreateSubKey(StartupKey);
                if (enabled) key.SetValue(StartupName, startupCommand, RegistryValueKind.String);
                else key.DeleteValue(StartupName, false);
            }
            catch (Exception error) when (error is UnauthorizedAccessException || error is SecurityException || error is IOException)
            {
                StartWithWindows.IsChecked = !enabled;
                MessageBox.Show("Pengaturan mulai otomatis tidak dapat disimpan untuk akun Windows ini.",
                    Title, MessageBoxButton.OK, MessageBoxImage.Warning);
            }
        }

        protected override void OnClosed(EventArgs args)
        {
            MatrixWebView.Dispose();
            base.OnClosed(args);
        }
    }
}
